<?php

namespace Tests\Feature\Equipment;

use App\Domains\Access\Enums\Role;
use App\Domains\Equipment\Enums\MaintenanceKind;
use App\Domains\Equipment\Models\Equipment;
use App\Domains\Equipment\Models\EquipmentType;
use App\Domains\Equipment\Models\MaintenanceLog;
use App\Domains\Equipment\Notifications\ServiceDue;
use App\Domains\Equipment\Services\EquipmentLogbook;
use App\Domains\Farms\Models\Farm;
use App\Domains\Inventory\Enums\ItemType;
use App\Domains\Inventory\Enums\MovementType;
use App\Domains\Inventory\Models\InventoryBalance;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\StockMovement;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\InventoryLedger;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Org\Resources\EquipmentResource\Pages\ViewEquipment;
use App\Filament\Org\Resources\EquipmentTypeResource\Pages\CreateEquipmentType;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class EquipmentTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $owner;

    private Equipment $tractor;

    private Warehouse $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create(['currency' => 'YER']);
        $this->farm = $this->farmFor($this->organization);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner, ['locale' => 'ar']);
        tenancy()->initialize($this->organization);
        $this->tractor = Equipment::query()->create([
            'name' => 'جرار ماسي 1', 'farm_id' => $this->farm->id, 'equipment_type_id' => $this->type('tractor')->id,
            'tracks_hours' => true, 'current_hours' => 100, 'service_interval_hours' => 250, 'remind_before_hours' => 10,
        ]);
        $this->store = Warehouse::query()->create(['name' => 'مخزن المزرعة', 'farm_id' => $this->farm->id]);
        tenancy()->end();
    }

    private function type(string $code): EquipmentType
    {
        return EquipmentType::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->firstOrFail();
    }

    private function logbook(): EquipmentLogbook
    {
        return app(EquipmentLogbook::class);
    }

    private function item(string $name, ItemType $type, string $dimension, string $unit, float $quantity, float $cost): InventoryItem
    {
        $item = InventoryItem::query()->create([
            'organization_id' => $this->organization->id, 'type' => $type, 'name' => $name, 'dimension' => $dimension, 'default_unit' => $unit,
        ]);
        app(InventoryLedger::class)->record($this->store, $item, MovementType::Purchase, ['quantity' => $quantity, 'unit' => $unit, 'total_cost' => $cost]);

        return $item;
    }

    private function stock(InventoryItem $item): float
    {
        return (float) InventoryBalance::query()->withoutGlobalScopes()->where('item_id', $item->id)->where('warehouse_id', $this->store->id)->value('quantity_base');
    }

    private function enterPanel(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('org'));
        Filament::setTenant($this->organization);
        tenancy()->initialize($this->organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);
    }

    #[Test]
    public function the_platform_types_are_seeded_in_both_languages(): void
    {
        $tractor = $this->type('tractor');
        $this->assertSame('جرار', $tractor->getTranslation('name', 'ar'));
        $this->assertSame('Tractor', $tractor->getTranslation('name', 'en'));
        $this->assertTrue($tractor->tracks_hours);
        $this->assertSame(['tractor', 'sprayer', 'pump', 'generator', 'vehicle', 'other'],
            EquipmentType::query()->withoutGlobalScopes()->whereNull('organization_id')->orderBy('sort')->pluck('code')->all());
    }

    #[Test]
    #[DataProvider('locales')]
    public function hour_readings_move_forward_only(string $locale): void
    {
        app()->setLocale($locale);
        $this->logbook()->recordReading($this->tractor, ['hours' => 130.5]);
        $this->assertEquals(130.5, (float) $this->tractor->refresh()->current_hours);

        try {
            $this->logbook()->recordReading($this->tractor, ['hours' => 120]);
            $this->fail('A lower reading must be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('130.5', $e->errors()['hours'][0]);
            $locale === 'ar' ? $this->assertMatchesRegularExpression('/\p{Arabic}/u', $e->errors()['hours'][0]) : $this->assertStringContainsString('cannot go back', $e->errors()['hours'][0]);
        }

        tenancy()->initialize($this->organization);
        $sprayer = Equipment::query()->create(['name' => 'Sprayer', 'equipment_type_id' => $this->type('sprayer')->id]);
        $this->expectException(ValidationException::class);
        $this->logbook()->recordReading($sprayer, ['hours' => 5]);
    }

    #[Test]
    public function managers_are_reminded_once_per_service_by_engine_hours(): void
    {
        Notification::fake();
        $manager = $this->memberOf($this->organization, Role::FarmManager);
        $worker = $this->memberOf($this->organization, Role::Worker);
        $other = $this->memberOf(Organization::factory()->create(), Role::OrgOwner);

        $this->logbook()->recordReading($this->tractor, ['hours' => 239]);
        Notification::assertNothingSent();

        // Due at 250, reminder 10 hours early.
        $this->logbook()->recordReading($this->tractor, ['hours' => 240]);
        Notification::assertSentTo([$this->owner, $manager], ServiceDue::class, function (ServiceDue $n, array $channels) {
            return $n->dueAtHours === 250.0 && $channels === ['database', 'mail'];
        });
        Notification::assertNotSentTo([$worker, $other], ServiceDue::class);

        // No second reminder for the same service point.
        $this->logbook()->recordReading($this->tractor, ['hours' => 260]);
        Notification::assertSentToTimes($this->owner, ServiceDue::class, 1);

        // The service resets the count: next due at 262 + 250 = 512.
        $this->logbook()->recordMaintenance($this->tractor, ['kind' => 'service', 'performed_on' => now()->toDateString(), 'hours' => 262]);
        $this->tractor->refresh();
        $this->assertEquals(262, (float) $this->tractor->last_service_hours);
        $this->assertEquals(512.0, $this->tractor->nextServiceAt());
        $this->logbook()->recordReading($this->tractor, ['hours' => 501]);
        Notification::assertSentToTimes($this->owner, ServiceDue::class, 1);
        $this->logbook()->recordReading($this->tractor, ['hours' => 502]);
        Notification::assertSentToTimes($this->owner, ServiceDue::class, 2);
    }

    #[Test]
    public function the_reminder_reads_in_each_persons_language(): void
    {
        $english = $this->memberOf($this->organization, Role::FarmManager, ['locale' => 'en']);
        app()->setLocale('en');
        $notification = new ServiceDue($this->tractor->id, 255, 250);

        $arabic = $notification->toDatabase($this->owner);
        $this->assertStringContainsString('حان موعد الخدمة: جرار ماسي 1', $arabic['title']);
        $this->assertStringContainsString('255', $arabic['body']);
        $this->assertStringContainsString("/org/{$this->organization->slug}/equipment/{$this->tractor->id}", json_encode($arabic['actions'], JSON_UNESCAPED_SLASHES));

        $this->assertStringContainsString('Service due: جرار ماسي 1', $notification->toDatabase($english)['title']);

        app()->setLocale('ar');
        $mail = $notification->toMail($this->owner);
        $this->assertSame('حان موعد الخدمة: جرار ماسي 1', $mail->subject);

        // Delivered for real: stored for the bell and mailed.
        Notification::fake();
        Notification::send($this->owner, $notification);
        Notification::assertSentTo($this->owner, ServiceDue::class, fn ($n, $channels) => in_array('mail', $channels, true));
    }

    #[Test]
    public function maintenance_takes_parts_and_fuel_from_stock_and_adds_their_cost(): void
    {
        $oil = $this->item('زيت محرك', ItemType::Other, 'volume', 'l', 20, 20000);       // 1,000 per litre
        $filter = $this->item('فلتر زيت', ItemType::Tool, 'count', 'pcs', 4, 12000);     // 3,000 each
        $this->actingAs($this->owner);

        $log = $this->logbook()->recordMaintenance($this->tractor, [
            'kind' => 'repair', 'performed_on' => now()->toDateString(), 'hours' => 180, 'labor_cost' => 5000,
            'performed_by' => 'ورشة الأمل', 'description' => 'تغيير زيت وفلتر',
            'parts' => [
                ['item_id' => $oil->id, 'warehouse_id' => $this->store->id, 'quantity' => 6, 'unit' => 'l'],
                ['item_id' => $filter->id, 'warehouse_id' => $this->store->id, 'quantity' => 1, 'unit' => 'pcs'],
            ],
        ]);

        $this->assertSame(MaintenanceKind::Repair, $log->kind);
        $this->assertEquals(9000, (float) $log->parts_cost);
        $this->assertEquals(14000, (float) $log->total_cost);
        $this->assertSame('YER', $log->currency);
        $this->assertEquals(14, $this->stock($oil));
        $this->assertEquals(3, $this->stock($filter));
        $this->assertSame(2, StockMovement::query()->withoutGlobalScopes()->where('equipment_id', $this->tractor->id)->where('type', 'usage')->count());

        // A repair does not reset the service count unless asked; the meter moves on.
        $this->tractor->refresh();
        $this->assertEquals(180, (float) $this->tractor->current_hours);
        $this->assertEquals(0, (float) $this->tractor->last_service_hours);

        tenancy()->initialize($this->organization);
        $this->tractor->update(['purchase_cost' => 9000000]);
        $this->assertSame('9014000.00', $this->logbook()->totalCost($this->tractor));
    }

    #[Test]
    public function a_job_with_too_few_parts_in_stock_saves_nothing(): void
    {
        $oil = $this->item('زيت محرك', ItemType::Other, 'volume', 'l', 5, 5000);
        $filter = $this->item('فلتر زيت', ItemType::Tool, 'count', 'pcs', 4, 12000);

        try {
            $this->logbook()->recordMaintenance($this->tractor, [
                'kind' => 'repair', 'performed_on' => now()->toDateString(),
                'parts' => [
                    ['item_id' => $filter->id, 'warehouse_id' => $this->store->id, 'quantity' => 1, 'unit' => 'pcs'],
                    ['item_id' => $oil->id, 'warehouse_id' => $this->store->id, 'quantity' => 6, 'unit' => 'l'],
                ],
            ]);
            $this->fail('Using more oil than in stock must fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('parts.1.quantity', $e->errors());
        }
        $this->assertEquals(4, $this->stock($filter));
        $this->assertSame(0, MaintenanceLog::query()->withoutGlobalScopes()->count());

        // Another farm's warehouse can't supply this farm's tractor.
        $other = $this->farmFor($this->organization);
        tenancy()->initialize($this->organization);
        $far = Warehouse::query()->create(['name' => 'Far', 'farm_id' => $other->id]);
        $this->expectException(ValidationException::class);
        $this->logbook()->recordMaintenance($this->tractor, ['kind' => 'repair', 'performed_on' => now()->toDateString(),
            'parts' => [['item_id' => $oil->id, 'warehouse_id' => $far->id, 'quantity' => 1, 'unit' => 'l']]]);
    }

    #[Test]
    public function who_can_log_hours_and_maintenance(): void
    {
        $worker = $this->memberOf($this->organization, Role::Worker);
        $this->assertFalse($worker->can('log', $this->tractor), 'A worker not on the farm');
        $this->farm->users()->attach($worker->id, ['id' => (string) Str::uuid7()]);
        $this->assertTrue($worker->fresh()->can('log', $this->tractor));

        $viewer = $this->memberOf($this->organization, Role::Viewer);
        $this->farm->users()->attach($viewer->id, ['id' => (string) Str::uuid7()]);
        $this->assertFalse($viewer->can('log', $this->tractor));
        $this->assertTrue($viewer->can('view', $this->tractor));
        $this->assertFalse($viewer->can('update', $this->tractor));

        $this->actingAs($viewer)->get("/org/{$this->organization->slug}/equipment/{$this->tractor->id}")->assertOk();
        $this->actingAs($viewer)->get("/org/{$this->organization->slug}/equipment/create")->assertForbidden();
        $this->actingAs($worker)->get("/org/{$this->organization->slug}/equipment/{$this->tractor->id}/edit")->assertForbidden();
    }

    #[Test]
    public function the_panel_goes_by_the_organizations_clock(): void
    {
        // 1:30 AM on 11 August in Yemen.
        $this->travelTo('2026-08-10 22:30:00');
        $this->enterPanel($this->owner);
        $log = fn (string $day) => Livewire::test(ViewEquipment::class, ['record' => $this->tractor->id])
            ->callAction('logMaintenance', ['kind' => 'repair', 'performed_on' => $day, 'labor_cost' => 0]);
        $log('2026-08-12')->assertHasActionErrors(['performed_on']);
        $log('2026-08-11')->assertHasNoActionErrors();
        $this->assertSame('2026-08-11', MaintenanceLog::query()->sole()->performed_on->toDateString());

        // Times are typed and shown in Yemen's time, and kept in UTC.
        Livewire::test(ViewEquipment::class, ['record' => $this->tractor->id])
            ->callAction('recordHours', ['hours' => 150, 'read_at' => '2026-08-11 01:00:00'])->assertHasNoActionErrors();
        $this->assertSame('2026-08-10 22:00', $this->tractor->refresh()->readings()->sole()->read_at->format('Y-m-d H:i'));
    }

    #[Test]
    public function hours_and_maintenance_are_entered_from_the_equipment_page(): void
    {
        $oil = $this->item('زيت محرك', ItemType::Other, 'volume', 'l', 5, 5000);
        app()->setLocale('ar');
        $this->enterPanel($this->owner);

        Livewire::test(ViewEquipment::class, ['record' => $this->tractor->id])
            ->callAction('recordHours', ['hours' => 150, 'read_at' => now()->subMinute()->format('Y-m-d H:i:s')])
            ->assertHasNoActionErrors();
        $this->assertEquals(150, (float) $this->tractor->refresh()->current_hours);

        Livewire::test(ViewEquipment::class, ['record' => $this->tractor->id])
            ->callAction('logMaintenance', [
                'kind' => 'service', 'performed_on' => now()->toDateString(), 'hours' => 152, 'resets_service' => true, 'labor_cost' => 2000,
                'parts' => [['item_id' => $oil->id, 'warehouse_id' => $this->store->id, 'quantity' => 9, 'unit' => 'l']],
            ])
            ->assertHasActionErrors(['parts.0.quantity']);
        $this->assertSame(0, MaintenanceLog::query()->count());

        Livewire::test(ViewEquipment::class, ['record' => $this->tractor->id])
            ->callAction('logMaintenance', [
                'kind' => 'service', 'performed_on' => now()->toDateString(), 'hours' => 152, 'resets_service' => true, 'labor_cost' => 2000,
                'parts' => [['item_id' => $oil->id, 'warehouse_id' => $this->store->id, 'quantity' => 4, 'unit' => 'l']],
            ])
            ->assertHasNoActionErrors();
        $this->assertEquals(6000, (float) MaintenanceLog::query()->value('total_cost'));
        $this->assertEquals(152, (float) $this->tractor->refresh()->last_service_hours);
    }

    #[Test]
    public function organizations_add_their_own_types_next_to_the_platform_list(): void
    {
        $this->enterPanel($this->owner);
        Livewire::test(CreateEquipmentType::class)
            ->fillForm(['name_translations' => ['ar' => 'حراثة', 'en' => 'Tiller'], 'tracks_hours' => true])
            ->call('create')->assertHasNoFormErrors();

        $mine = EquipmentType::query()->where('organization_id', $this->organization->id)->firstOrFail();
        $this->assertSame('Tiller', $mine->getTranslation('name', 'en'));
        $this->assertSame(7, EquipmentType::query()->count());
        $this->assertTrue($this->owner->can('update', $mine));
        $this->assertFalse($this->owner->can('update', $this->type('tractor')));

        tenancy()->initialize(Organization::factory()->create());
        $this->assertSame(6, EquipmentType::query()->count());
    }
}

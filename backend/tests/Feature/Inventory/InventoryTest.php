<?php

namespace Tests\Feature\Inventory;

use App\Domains\Access\Enums\Role;
use App\Domains\Analysis\Enums\Measurement;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\CropVariety;
use App\Domains\Farms\Models\Farm;
use App\Domains\Inventory\Enums\ItemType;
use App\Domains\Inventory\Enums\MovementType;
use App\Domains\Inventory\Models\HarvestGrade;
use App\Domains\Inventory\Models\HarvestLot;
use App\Domains\Inventory\Models\InventoryBalance;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\StockMovement;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\InventoryLedger;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Concerns\InventorySchema;
use App\Filament\Org\Resources\FarmResource;
use App\Filament\Org\Resources\HarvestGradeResource\Pages\ListHarvestGrades;
use App\Filament\Org\Resources\InventoryBalanceResource;
use App\Filament\Org\Resources\InventoryItemResource\Pages\EditInventoryItem;
use App\Filament\Org\Resources\StockMovementResource;
use App\Filament\Org\Resources\StockMovementResource\Pages\CreateStockMovement;
use App\Filament\Org\Resources\WarehouseResource;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class InventoryTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $owner;

    private Warehouse $store;

    private Warehouse $shared;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create(['currency' => 'YER', 'default_locale' => 'ar']);
        $this->farm = $this->farmFor($this->organization);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner);
        tenancy()->initialize($this->organization);
        $this->store = Warehouse::query()->create(['name' => 'مخزن المزرعة', 'farm_id' => $this->farm->id]);
        $this->shared = Warehouse::query()->create(['name' => 'المخزن المركزي']);
        tenancy()->end();
    }

    private function item(array $attributes = []): InventoryItem
    {
        return InventoryItem::query()->create([
            'organization_id' => $this->organization->id, 'type' => ItemType::Fertilizer, 'name' => 'يوريا 46%',
            'dimension' => 'mass', 'default_unit' => 'kg', ...$attributes,
        ]);
    }

    private function ledger(): InventoryLedger
    {
        return app(InventoryLedger::class);
    }

    private function balance(Warehouse $warehouse, InventoryItem $item): InventoryBalance
    {
        return InventoryBalance::query()->withoutGlobalScopes()->where('warehouse_id', $warehouse->id)->where('item_id', $item->id)->firstOrFail();
    }

    private function crop(string $code): Crop
    {
        return Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->firstOrFail();
    }

    private function variety(string $crop, string $code): CropVariety
    {
        return CropVariety::query()->withoutGlobalScopes()->whereNull('organization_id')->where('crop_id', $this->crop($crop)->id)->where('code', $code)->firstOrFail();
    }

    private function enterPanel(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('org'));
        Filament::setTenant($this->organization);
        tenancy()->initialize($this->organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);
    }

    #[Test]
    public function purchases_keep_a_weighted_average_cost_and_use_is_valued_at_it(): void
    {
        $urea = $this->item();

        $this->ledger()->record($this->store, $urea, MovementType::Purchase, ['quantity' => 100, 'unit' => 'kg', 'total_cost' => 50000]);
        $this->assertEquals(500, (float) $this->balance($this->store, $urea)->average_cost);

        // Units convert: 0.05 t = 50 kg.
        $this->ledger()->record($this->store, $urea, MovementType::Purchase, ['quantity' => '0.05', 'unit' => 't', 'total_cost' => 30000]);
        $balance = $this->balance($this->store, $urea);
        $this->assertEquals(150, (float) $balance->quantity_base);
        $this->assertEqualsWithDelta(533.333333, (float) $balance->average_cost, 0.0001);

        $use = $this->ledger()->record($this->store, $urea, MovementType::Usage, ['quantity' => 30, 'unit' => 'kg']);
        $this->assertEquals(-30, (float) $use->quantity_base);
        $this->assertEqualsWithDelta(16000, (float) $use->total_cost, 0.01);
        $this->assertEquals(120, (float) $use->balance_after);
        $this->assertSame('YER', $use->currency);
        $this->assertEqualsWithDelta(533.333333, (float) $this->balance($this->store, $urea)->average_cost, 0.0001);
    }

    #[Test]
    #[DataProvider('locales')]
    public function stock_cannot_go_below_zero_or_use_a_unit_of_another_kind(string $locale): void
    {
        app()->setLocale($locale);
        $urea = $this->item();
        $this->ledger()->record($this->store, $urea, MovementType::Purchase, ['quantity' => 10, 'unit' => 'kg']);

        try {
            $this->ledger()->record($this->store, $urea, MovementType::Sale, ['quantity' => 11, 'unit' => 'kg']);
            $this->fail('Selling more than the stock must fail.');
        } catch (ValidationException $e) {
            $message = $e->errors()['quantity'][0];
            $this->assertStringContainsString('10', $message);
            $locale === 'ar' ? $this->assertMatchesRegularExpression('/\p{Arabic}/u', $message) : $this->assertStringContainsString('Not enough stock', $message);
        }

        $this->expectException(ValidationException::class);
        $this->ledger()->record($this->store, $urea, MovementType::Purchase, ['quantity' => 5, 'unit' => 'l']);
    }

    #[Test]
    public function a_transfer_moves_stock_at_the_sending_warehouse_average_cost(): void
    {
        $diesel = $this->item(['type' => ItemType::Fuel, 'name' => 'ديزل', 'dimension' => 'volume', 'default_unit' => 'l']);
        $this->ledger()->record($this->shared, $diesel, MovementType::Purchase, ['quantity' => 200, 'unit' => 'l', 'total_cost' => 200000]);

        ['out' => $out, 'in' => $in] = $this->ledger()->transfer($this->shared, $this->store, $diesel, ['quantity' => 50, 'unit' => 'l']);

        $this->assertSame($out->transfer_id, $in->transfer_id);
        $this->assertEquals(150, (float) $this->balance($this->shared, $diesel)->quantity_base);
        $this->assertEquals(50, (float) $this->balance($this->store, $diesel)->quantity_base);
        $this->assertEquals(1000, (float) $this->balance($this->store, $diesel)->average_cost);

        $this->expectException(ValidationException::class);
        $this->ledger()->transfer($this->store, $this->store, $diesel, ['quantity' => 1, 'unit' => 'l']);
    }

    #[Test]
    public function a_harvest_from_plants_becomes_graded_stock_with_lot_codes(): void
    {
        $coffee = $this->crop('coffee');
        $udaini = $this->variety('coffee', 'udaini');
        $this->actingAs($this->owner);
        $ids = collect(range(1, 4))->map(fn ($i) => $this->postJson("/farms/{$this->farm->id}/plants", [
            'longitude' => 44.2 + $i / 10000, 'latitude' => 15.35, 'crop_id' => $coffee->id, 'crop_variety_id' => $udaini->id,
        ])->json('plant.id'))->all();

        tenancy()->initialize($this->organization);
        $first = HarvestGrade::query()->create(['name' => 'درجة أولى', 'sort' => 0]);
        $second = HarvestGrade::query()->create(['name' => 'درجة ثانية', 'sort' => 1]);
        tenancy()->end();

        $response = $this->postJson("/farms/{$this->farm->id}/harvests", [
            'harvested_on' => now()->toDateString(),
            'plant_ids' => $ids,
            'lots' => [
                ['harvest_grade_id' => $first->id, 'quantity' => 120, 'unit' => 'kg', 'warehouse_id' => $this->store->id],
                ['harvest_grade_id' => $second->id, 'quantity' => 30, 'unit' => 'kg', 'warehouse_id' => $this->shared->id],
            ],
        ])->assertCreated();

        $this->assertCount(2, $response->json('harvest.lots'));
        $this->assertMatchesRegularExpression('/^L\d{6}-[2-9A-HJ-NP-Z]{4}$/', $response->json('harvest.lots.0'));

        // The crop and variety come from the plants; one stock item per grade, named in the organization's language.
        $items = InventoryItem::query()->withoutGlobalScopes()->where('type', ItemType::HarvestedCrop)->orderBy('name')->get();
        $this->assertSame(['بن عربي · عديني · درجة أولى', 'بن عربي · عديني · درجة ثانية'], $items->pluck('name')->all());
        $this->assertEquals(120, (float) $this->balance($this->store, $items[0])->quantity_base);
        $this->assertEquals(30, (float) $this->balance($this->shared, $items[1])->quantity_base);

        $lot = HarvestLot::query()->withoutGlobalScopes()->where('harvest_grade_id', $first->id)->firstOrFail();
        $movement = StockMovement::query()->withoutGlobalScopes()->findOrFail($lot->stock_movement_id);
        $this->assertSame(MovementType::Harvest, $movement->type);
        $this->assertSame($lot->code, $movement->reference);
        $this->assertEqualsCanonicalizing($ids, $lot->harvest->plants()->withoutGlobalScopes()->pluck('plants.id')->all());

        // Harvested crops are then sold from stock like any item.
        $this->ledger()->record($this->store, $items[0], MovementType::Sale, ['quantity' => 100, 'unit' => 'kg', 'total_price' => 450000, 'counterparty' => 'تاجر']);
        $this->assertEquals(20, (float) $this->balance($this->store, $items[0])->quantity_base);
    }

    #[Test]
    public function a_harvest_needs_one_crop_and_a_warehouse_the_farm_can_use(): void
    {
        $this->actingAs($this->owner);
        $mango = $this->postJson("/farms/{$this->farm->id}/plants", ['longitude' => 44.2, 'latitude' => 15.35, 'crop_id' => $this->crop('mango')->id])->json('plant.id');
        $banana = $this->postJson("/farms/{$this->farm->id}/plants", ['longitude' => 44.2001, 'latitude' => 15.35, 'crop_id' => $this->crop('banana')->id])->json('plant.id');
        $lot = ['quantity' => 10, 'unit' => 'kg', 'warehouse_id' => $this->store->id];

        $this->postJson("/farms/{$this->farm->id}/harvests", ['harvested_on' => now()->toDateString(), 'plant_ids' => [$mango, $banana], 'lots' => [$lot]])
            ->assertUnprocessable()->assertJsonValidationErrors('crop_id');
        $this->postJson("/farms/{$this->farm->id}/harvests", ['harvested_on' => now()->toDateString(), 'plant_ids' => [$mango, $banana], 'crop_id' => $this->crop('mango')->id, 'lots' => [$lot]])
            ->assertCreated();

        // Another farm's own warehouse cannot receive this farm's harvest.
        $otherFarm = $this->farmFor($this->organization);
        tenancy()->initialize($this->organization);
        $otherStore = Warehouse::query()->create(['name' => 'Other', 'farm_id' => $otherFarm->id]);
        tenancy()->end();
        $this->postJson("/farms/{$this->farm->id}/harvests", ['harvested_on' => now()->toDateString(), 'plant_ids' => [$mango], 'lots' => [[...$lot, 'warehouse_id' => $otherStore->id]]])
            ->assertUnprocessable()->assertJsonValidationErrors('lots.0.warehouse_id');
        $this->postJson("/farms/{$this->farm->id}/harvests", ['harvested_on' => $this->farm->today()->addDay()->toDateString(), 'plant_ids' => [$mango], 'lots' => [$lot]])
            ->assertUnprocessable()->assertJsonValidationErrors('harvested_on');
    }

    #[Test]
    public function workers_log_harvests_and_viewers_cannot(): void
    {
        $this->actingAs($this->owner);
        $plant = $this->postJson("/farms/{$this->farm->id}/plants", ['longitude' => 44.2, 'latitude' => 15.35, 'crop_id' => $this->crop('qat')->id])->json('plant.id');
        $body = ['harvested_on' => now()->toDateString(), 'plant_ids' => [$plant], 'lots' => [['quantity' => 2, 'unit' => 'kg', 'warehouse_id' => $this->store->id]]];

        $supervisor = $this->memberOf($this->organization, Role::Supervisor);
        $this->farm->users()->attach($supervisor->id, ['id' => (string) Str::uuid7()]);
        $this->actingAs($supervisor)->postJson("/farms/{$this->farm->id}/harvests", $body)->assertCreated();

        $viewer = $this->memberOf($this->organization, Role::Viewer);
        $this->actingAs($viewer)->postJson("/farms/{$this->farm->id}/harvests", $body)->assertForbidden();
        $this->actingAs($viewer)->get("/org/{$this->organization->slug}/stock-movements/create")->assertForbidden();
        $this->actingAs($viewer)->get("/org/{$this->organization->slug}/inventory-balances")->assertOk();
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_harvest_page_totals_by_crop_grade_and_variety(string $locale): void
    {
        $this->actingAs($this->owner);
        $plant = $this->postJson("/farms/{$this->farm->id}/plants", [
            'longitude' => 44.2, 'latitude' => 15.35, 'crop_id' => $this->crop('grape')->id, 'crop_variety_id' => $this->variety('grape', 'raziqi')->id,
        ])->json('plant.id');
        $this->postJson("/farms/{$this->farm->id}/harvests", ['harvested_on' => now()->toDateString(), 'plant_ids' => [$plant], 'lots' => [['quantity' => 3, 'unit' => 't', 'warehouse_id' => $this->store->id]]])->assertCreated();

        // Phase 4: harvest by variety is part of the standard reports.
        $page = $this->get("/farms/{$this->farm->id}/harvests?lang={$locale}")->assertOk();
        $this->assertStringContainsString("lang=\"{$locale}\"", $page->getContent());
        $props = $page->viewData('page')['props'];
        $this->assertTrue($props['summary']['by_variety']);
        $this->assertEquals(3000, $props['summary']['crops'][0]['kg']);
        $this->assertSame('grape', $props['summary']['crops'][0]['code']);
        $this->assertSame($this->variety('grape', 'raziqi')->getTranslation('name', $locale), $props['summary']['crops'][0]['varieties'][0]['variety']);
    }

    #[Test]
    public function stock_is_entered_in_the_panel_through_the_ledger(): void
    {
        $urea = $this->item();
        $this->actingAs($this->owner);
        app()->setLocale('ar');
        $this->enterPanel();

        Livewire::test(CreateStockMovement::class)
            ->fillForm(['type' => 'purchase', 'item_id' => $urea->id, 'warehouse_id' => $this->store->id, 'quantity' => 40, 'unit' => 'kg', 'total_cost' => 20000, 'occurred_at' => now()->subHour()->format('Y-m-d H:i:s')])
            ->call('create')->assertHasNoFormErrors();
        $this->assertEquals(40, (float) $this->balance($this->store, $urea)->quantity_base);

        Livewire::test(CreateStockMovement::class)
            ->fillForm(['type' => 'usage', 'item_id' => $urea->id, 'warehouse_id' => $this->store->id, 'quantity' => 41, 'unit' => 'kg', 'occurred_at' => now()->subHour()->format('Y-m-d H:i:s')])
            ->call('create')->assertHasFormErrors(['quantity']);

        Livewire::test(CreateStockMovement::class)
            ->fillForm(['type' => 'transfer', 'item_id' => $urea->id, 'warehouse_id' => $this->store->id, 'to_warehouse_id' => $this->shared->id, 'quantity' => 15, 'unit' => 'kg', 'occurred_at' => now()->subHour()->format('Y-m-d H:i:s')])
            ->call('create')->assertHasNoFormErrors();
        $this->assertEquals(15, (float) $this->balance($this->shared, $urea)->quantity_base);

        Livewire::test(ListHarvestGrades::class)->callAction('suggested');
        $this->assertSame(['درجة أولى', 'درجة ثانية', 'درجة ثالثة', 'مرفوض'], HarvestGrade::query()->orderBy('sort')->pluck('name')->all());
    }

    #[Test]
    public function other_organizations_cannot_see_or_use_the_stock(): void
    {
        $urea = $this->item();
        $this->ledger()->record($this->store, $urea, MovementType::Purchase, ['quantity' => 10, 'unit' => 'kg']);
        $other = Organization::factory()->create();
        $otherOwner = $this->memberOf($other, Role::OrgOwner);

        tenancy()->initialize($other);
        $this->assertSame(0, StockMovement::query()->count());
        $this->assertSame(0, Warehouse::query()->count());
        tenancy()->end();

        $theirFarm = $this->farmFor($other);
        $this->actingAs($otherOwner)->postJson("/farms/{$theirFarm->id}/harvests", [
            'harvested_on' => now()->toDateString(), 'crop_id' => $this->crop('mango')->id, 'land_unit_id' => null, 'plant_ids' => [],
            'lots' => [['quantity' => 1, 'unit' => 'kg', 'warehouse_id' => $this->shared->id]],
        ])->assertUnprocessable();

        $this->expectException(ValidationException::class);
        $theirStore = Warehouse::query()->create(['organization_id' => $other->id, 'name' => 'x']);
        $this->ledger()->record($theirStore, $urea, MovementType::Purchase, ['quantity' => 1, 'unit' => 'kg']);
    }

    #[Test]
    #[DataProvider('locales')]
    public function a_fertilizer_records_every_nutrient_it_contains(string $locale): void
    {
        app()->setLocale($locale);
        $this->owner->update(['locale' => $locale]);
        $this->actingAs($this->owner);
        $this->enterPanel();
        $item = $this->item(['n_pct' => 46]);

        Livewire::test(EditInventoryItem::class, ['record' => $item->id])
            ->assertSee(__('sections.fertilizer_contents'))->assertSee(__('fields.zn_pct'))
            ->fillForm(['zn_pct' => 101])->call('save')->assertHasFormErrors(['zn_pct'])
            ->fillForm(['zn_pct' => 0.025])->call('save')->assertHasNoFormErrors();

        $item->refresh();
        $this->assertSame('0.025', $item->zn_pct);
        $this->assertTrue($item->contains(Measurement::Zinc));
        $this->assertTrue($item->contains(Measurement::NitrateNitrogen));
        $this->assertFalse($item->contains(Measurement::Potassium));
        $this->assertFalse($item->contains(Measurement::Ph));

        $pesticide = $this->item(['type' => ItemType::Pesticide, 'name' => 'مبيد']);
        Livewire::test(EditInventoryItem::class, ['record' => $pesticide->id])->assertDontSee(__('sections.fertilizer_contents'));
    }

    #[Test]
    public function members_see_only_the_farms_and_stores_they_work_on(): void
    {
        $other = $this->farmFor($this->organization, ['name' => 'Other farm']);
        $supervisor = $this->memberOf($this->organization, Role::Supervisor);
        $this->farm->users()->attach($supervisor->id, ['id' => (string) Str::uuid7()]);
        tenancy()->initialize($this->organization);
        $hidden = Warehouse::query()->create(['name' => 'Other store', 'farm_id' => $other->id]);
        $item = $this->item();
        foreach ([$this->store, $this->shared, $hidden] as $store) {
            $this->ledger()->record($store, $item, MovementType::Purchase, ['quantity' => 5, 'unit' => 'kg', 'total_cost' => 10]);
        }
        $open = function (User $user): void {
            $this->actingAs($user);
            Filament::setCurrentPanel(Filament::getPanel('org'));
            Filament::setTenant($this->organization);
            app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);
        };

        $open($supervisor);
        $this->assertEqualsCanonicalizing([$this->store->id, $this->shared->id], WarehouseResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$this->farm->id], FarmResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame(2, InventoryBalanceResource::getEloquentQuery()->count());
        $this->assertSame(2, StockMovementResource::getEloquentQuery()->count());
        $this->assertArrayNotHasKey($hidden->id, InventorySchema::warehouses());

        $open($this->owner);
        $this->assertSame(3, WarehouseResource::getEloquentQuery()->count());
        $this->assertSame(2, FarmResource::getEloquentQuery()->count());
        $this->assertSame(3, StockMovementResource::getEloquentQuery()->count());
    }
}

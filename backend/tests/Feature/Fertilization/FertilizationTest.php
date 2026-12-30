<?php

namespace Tests\Feature\Fertilization;

use App\Domains\Access\Enums\Role;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\GrowthStage;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Fertilization\Models\FertilizerApplication;
use App\Domains\Inventory\Enums\ItemType;
use App\Domains\Inventory\Enums\MovementType;
use App\Domains\Inventory\Models\InventoryBalance;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\InventoryLedger;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Org\Resources\FertilizationPlanResource\Pages\CreateFertilizationPlan;
use App\Filament\Org\Resources\FertilizationPlanResource\Pages\EditFertilizationPlan;
use App\Filament\Org\Resources\FertilizationPlanResource\Pages\ListFertilizationPlans;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class FertilizationTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $owner;

    private User $manager;

    private User $engineer;

    private User $worker;

    private LandUnit $blockA;

    private LandUnit $blockB;

    private InventoryItem $urea;

    private Warehouse $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create(['default_locale' => 'ar', 'currency' => 'YER']);
        $this->farm = $this->farmFor($this->organization);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner);
        $this->manager = $this->memberOf($this->organization, Role::FarmManager);
        $this->engineer = $this->memberOf($this->organization, Role::AgriEngineer);
        $this->worker = $this->memberOf($this->organization, Role::Supervisor);
        foreach ([$this->engineer, $this->worker] as $user) {
            $this->farm->users()->attach($user->id, ['id' => (string) Str::uuid7()]);
        }
        tenancy()->initialize($this->organization);
        $this->blockA = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'قطعة أ']);
        $this->blockB = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'قطعة ب']);
        $this->urea = InventoryItem::query()->create(['type' => ItemType::Fertilizer, 'name' => 'يوريا 46%', 'dimension' => 'mass', 'default_unit' => 'kg']);
        $this->store = Warehouse::query()->create(['name' => 'مخزن المزرعة', 'farm_id' => $this->farm->id]);
        app(InventoryLedger::class)->record($this->store, $this->urea, MovementType::Purchase, ['quantity' => 100, 'unit' => 'kg', 'total_cost' => 50000]);
        tenancy()->end();
    }

    private function crop(string $code): Crop
    {
        return Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->firstOrFail();
    }

    private function stage(string $crop, string $bbch): GrowthStage
    {
        return GrowthStage::query()->where('crop_id', $this->crop($crop)->id)->where('bbch_code', $bbch)->firstOrFail();
    }

    private function enterPanel(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('org'));
        Filament::setTenant($this->organization);
        tenancy()->initialize($this->organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);
    }

    private function plan(): FertilizationPlan
    {
        tenancy()->initialize($this->organization);
        $plan = FertilizationPlan::query()->create(['farm_id' => $this->farm->id, 'crop_id' => $this->crop('mango')->id, 'name' => 'تسميد المانجو 2027']);
        $line = $plan->lines()->create(['item_id' => $this->urea->id, 'method' => 'soil', 'growth_stage_id' => $this->stage('mango', '6')->id, 'sort' => 0]);
        $line->amounts()->create(['land_unit_id' => $this->blockA->id, 'quantity' => 20, 'unit' => 'kg']);
        $line->amounts()->create(['land_unit_id' => $this->blockB->id, 'quantity' => 35, 'unit' => 'kg']);
        tenancy()->end();

        return $plan->refresh();
    }

    private function balance(): float
    {
        return (float) InventoryBalance::query()->withoutGlobalScopes()->where('warehouse_id', $this->store->id)->where('item_id', $this->urea->id)->value('quantity_base');
    }

    #[Test]
    public function managers_write_plans_with_an_amount_per_section_and_engineers_approve_them(): void
    {
        $this->enterPanel($this->manager);
        $mango = $this->crop('mango');
        Livewire::test(CreateFertilizationPlan::class)
            ->fillForm([
                'name' => 'Mango 2027', 'farm_id' => $this->farm->id, 'crop_id' => $mango->id,
                'lines' => [[
                    'item_id' => $this->urea->id, 'method' => 'fertigation', 'growth_stage_id' => $this->stage('mango', '6')->id,
                    'amounts' => [
                        ['land_unit_id' => $this->blockA->id, 'quantity' => 12, 'unit' => 'kg'],
                        ['land_unit_id' => $this->blockB->id, 'quantity' => 18, 'unit' => 'kg'],
                    ],
                ]],
            ])
            ->call('create')->assertHasNoFormErrors();
        $plan = FertilizationPlan::query()->with('lines.amounts')->firstOrFail();
        $this->assertSame('not_approved', $plan->approvalState());
        $this->assertEqualsCanonicalizing([12.0, 18.0], $plan->lines[0]->amounts->map(fn ($a) => (float) $a->quantity)->all());

        // A sectioned farm needs a section on every amount.
        Livewire::test(CreateFertilizationPlan::class)
            ->fillForm(['name' => 'X', 'farm_id' => $this->farm->id, 'crop_id' => $mango->id, 'lines' => [[
                'item_id' => $this->urea->id, 'method' => 'soil', 'amounts' => [['land_unit_id' => null, 'quantity' => 5, 'unit' => 'kg']],
            ]]])
            ->call('create')->assertHasFormErrors();

        // Farm managers can't approve; engineers can.
        Livewire::test(ListFertilizationPlans::class)->assertTableActionHidden('approve', $plan);
        $this->enterPanel($this->engineer);
        Livewire::test(ListFertilizationPlans::class)->callTableAction('approve', $plan, ['approval_note' => 'مناسبة'])->assertHasNoTableActionErrors();
        $plan->refresh();
        $this->assertSame('approved', $plan->approvalState());
        $this->assertSame($this->engineer->id, $plan->approved_by);

        // Any change afterwards marks the approval, but the plan stays usable.
        $this->enterPanel($this->manager);
        $plan->lines[0]->amounts[0]->update(['quantity' => 15]);
        $this->assertSame('changed', $plan->refresh()->approvalState());
        $this->assertTrue($plan->is_active);
        $this->enterPanel($this->engineer);
        Livewire::test(EditFertilizationPlan::class, ['record' => $plan->id])->callAction('approve', ['approval_note' => null])->assertHasNoActionErrors();
        $this->assertSame('approved', $plan->refresh()->approvalState());

        // Workers see plans on the farm but can't write them.
        $this->actingAs($this->worker)->get("/org/{$this->organization->slug}/fertilization-plans")->assertOk();
        $this->actingAs($this->worker)->get("/org/{$this->organization->slug}/fertilization-plans/create")->assertForbidden();
        $this->actingAs($this->worker)->get("/org/{$this->organization->slug}/fertilization-plans/{$plan->id}/edit")->assertForbidden();
    }

    #[Test]
    public function workers_record_the_actual_amount_per_section_and_it_leaves_stock(): void
    {
        $plan = $this->plan();
        $line = $plan->lines()->firstOrFail();
        $url = "/farms/{$this->farm->id}/fertilizer-applications";
        $body = [
            'fertilization_plan_line_id' => $line->id, 'warehouse_id' => $this->store->id, 'applied_on' => now()->toDateString(),
            'areas' => [
                ['land_unit_id' => $this->blockA->id, 'quantity' => 18, 'unit' => 'kg'],
                ['land_unit_id' => $this->blockB->id, 'quantity' => 35000, 'unit' => 'g'],
            ],
        ];

        $this->actingAs($this->worker)->postJson($url, $body)->assertCreated();
        $this->assertEqualsWithDelta(47, $this->balance(), 0.0001);
        $application = FertilizerApplication::query()->withoutGlobalScopes()->with('areas')->firstOrFail();
        $this->assertSame($plan->id, $application->fertilization_plan_id);
        $this->assertSame('soil', $application->method->value);
        $a = $application->areas->firstWhere('land_unit_id', $this->blockA->id);
        $this->assertEquals([18, 20], [(float) $a->quantity, (float) $a->planned_quantity]);
        $this->assertNotNull($a->stock_movement_id);

        // Not enough stock: nothing is recorded.
        $this->actingAs($this->worker)->postJson($url, [...$body, 'areas' => [['land_unit_id' => $this->blockA->id, 'quantity' => 60, 'unit' => 'kg']]])
            ->assertUnprocessable()->assertJsonValidationErrors('areas.0.quantity');
        $this->assertSame(1, FertilizerApplication::query()->withoutGlobalScopes()->count());
        // A unit of another kind, a missing section on a sectioned farm, no amounts at all.
        $this->actingAs($this->worker)->postJson($url, [...$body, 'areas' => [['land_unit_id' => $this->blockA->id, 'quantity' => 1, 'unit' => 'l']]])
            ->assertUnprocessable()->assertJsonValidationErrors('areas.0.unit');
        $this->actingAs($this->worker)->postJson($url, [...$body, 'areas' => [['land_unit_id' => null, 'quantity' => 1, 'unit' => 'kg']]])
            ->assertUnprocessable()->assertJsonValidationErrors('areas.0.land_unit_id');
        $this->actingAs($this->worker)->postJson($url, [...$body, 'areas' => [['land_unit_id' => $this->blockA->id, 'quantity' => null, 'unit' => 'kg']]])
            ->assertUnprocessable()->assertJsonValidationErrors('areas');

        // Without a plan: any fertilizer from stock, with a method.
        $this->actingAs($this->worker)->postJson($url, [
            'item_id' => $this->urea->id, 'method' => 'foliar', 'warehouse_id' => $this->store->id, 'applied_on' => now()->toDateString(),
            'areas' => [['land_unit_id' => $this->blockB->id, 'quantity' => 2, 'unit' => 'kg']],
        ])->assertCreated();
        $this->assertEqualsWithDelta(45, $this->balance(), 0.0001);

        $viewer = $this->memberOf($this->organization, Role::Viewer);
        $this->actingAs($viewer)->postJson($url, $body)->assertForbidden();
    }

    #[Test]
    public function applications_show_in_the_history_of_plants_in_the_section(): void
    {
        $this->actingAs($this->owner);
        $inA = $this->postJson("/farms/{$this->farm->id}/plants", ['longitude' => 44.2, 'latitude' => 15.35, 'crop_id' => $this->crop('mango')->id, 'land_unit_id' => $this->blockA->id])->json('plant.id');
        $inB = $this->postJson("/farms/{$this->farm->id}/plants", ['longitude' => 44.2001, 'latitude' => 15.35, 'crop_id' => $this->crop('mango')->id, 'land_unit_id' => $this->blockB->id])->json('plant.id');
        $line = $this->plan()->lines()->firstOrFail();
        $this->actingAs($this->worker)->postJson("/farms/{$this->farm->id}/fertilizer-applications", [
            'fertilization_plan_line_id' => $line->id, 'warehouse_id' => $this->store->id, 'applied_on' => now()->toDateString(),
            'areas' => [['land_unit_id' => $this->blockA->id, 'quantity' => 20, 'unit' => 'kg'], ['land_unit_id' => $this->blockB->id, 'quantity' => '', 'unit' => 'kg']],
        ])->assertCreated();

        $entry = collect($this->getJson("/farms/{$this->farm->id}/plants/{$inA}/timeline")->json('timeline'))->firstWhere('type', 'fertilizer');
        $this->assertSame('يوريا 46%', $entry['item']);
        $this->assertSame('قطعة أ', $entry['area']);
        $this->assertEquals(20, $entry['quantity']);
        $this->assertNull(collect($this->getJson("/farms/{$this->farm->id}/plants/{$inB}/timeline")->json('timeline'))->firstWhere('type', 'fertilizer'));
    }

    #[Test]
    public function the_map_offers_the_farm_plans_with_planned_amounts(): void
    {
        $this->plan();
        $this->actingAs($this->worker)->get("/farms/{$this->farm->id}/map")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('can.fertilizer', true)
                ->has('options.fertilizer.plans', 1)
                ->where('options.fertilizer.plans.0.lines.0.amounts.0.quantity', 20)
                ->has('options.fertilizer.items', 1)
                ->has('options.fertilizer.methods', 3));
    }
}

<?php

namespace Tests\Feature\Health;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\Role;
use App\Domains\Billing\Models\Addon;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Services\FieldHistory;
use App\Domains\Inventory\Models\Harvest;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Irrigation\Models\IrrigationAsset;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tenancy\Models\Membership;
use App\Domains\Tenancy\Models\Organization;
use App\Domains\Tenancy\Services\Members;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class FieldHistoryTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $owner;

    private User $doctor;

    private LandUnit $field;

    private LandUnit $blockA;

    private LandUnit $blockB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create(['default_locale' => 'en']);
        $this->farm = $this->farmFor($this->organization);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner, ['name' => 'Owner']);
        $this->doctor = $this->memberOf($this->organization, Role::AgriDoctor, ['name' => 'Doctor']);
        $this->farm->users()->attach($this->doctor->id, ['id' => (string) Str::uuid7()]);
        $this->subscribe($this->farm, 'basic', ['agri_doctor']);
        tenancy()->initialize($this->organization);
        $this->field = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'field', 'name' => 'Field 1']);
        $this->blockA = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'Block A', 'parent_id' => $this->field->id]);
        $this->blockB = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'Block B', 'parent_id' => $this->field->id]);
        tenancy()->end();
    }

    private function mango(): string
    {
        return Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', 'mango')->value('id');
    }

    private function plant(LandUnit $unit, float $longitude = 44.2): string
    {
        return $this->actingAs($this->owner)->postJson("/farms/{$this->farm->id}/plants", [
            'longitude' => $longitude, 'latitude' => 15.35, 'crop_id' => $this->mango(), 'land_unit_id' => $unit->id,
        ])->assertCreated()->json('plant.id');
    }

    private function report(array $data): HealthCase
    {
        $this->actingAs($this->owner)->post("/farms/{$this->farm->id}/cases", ['severity' => 'moderate', 'description' => 'Yellow leaves', ...$data])
            ->assertRedirect()->assertSessionHasNoErrors();

        return HealthCase::query()->withoutGlobalScopes()->latest('opened_at')->latest('number')->firstOrFail();
    }

    private function base(): array
    {
        return ['id' => (string) Str::uuid7(), 'organization_id' => $this->organization->id, 'farm_id' => $this->farm->id, 'created_at' => now(), 'updated_at' => now()];
    }

    /** Fertilizer for each block and the whole farm, a pump on block A and on block B, tasks, a stage, a harvest and a note. */
    private function fieldWork(string $tree, string $otherTree): void
    {
        $item = ['id' => (string) Str::uuid7(), 'organization_id' => $this->organization->id, 'type' => 'fertilizer', 'name' => 'Urea', 'dimension' => 'mass', 'default_unit' => 'kg', 'created_at' => now(), 'updated_at' => now()];
        DB::table('inventory_items')->insert($item);
        $store = [...$this->base(), 'name' => 'Store'];
        DB::table('warehouses')->insert($store);
        foreach ([[$this->blockA->id, 20], [$this->blockB->id, 30], [null, 5], [$this->blockA->id, 9, now()->subMonths(13)]] as $row) {
            $application = [...$this->base(), 'item_id' => $item['id'], 'warehouse_id' => $store['id'], 'applied_on' => ($row[2] ?? now())->toDateString(), 'method' => 'soil'];
            DB::table('fertilizer_applications')->insert($application);
            DB::table('fertilizer_application_areas')->insert(['id' => (string) Str::uuid7(), 'fertilizer_application_id' => $application['id'],
                'land_unit_id' => $row[0], 'quantity' => $row[1], 'unit' => 'kg', 'created_at' => now(), 'updated_at' => now()]);
        }

        tenancy()->initialize($this->organization);
        $pump = IrrigationAsset::query()->create(['farm_id' => $this->farm->id, 'type' => 'pump', 'name' => 'Pump A', 'condition' => 'needs_repair']);
        $pump->landUnits()->attach($this->blockA->id);
        IrrigationAsset::query()->create(['farm_id' => $this->farm->id, 'type' => 'pump', 'name' => 'Pump B'])->landUnits()->attach($this->blockB->id);
        Task::query()->create(['farm_id' => $this->farm->id, 'land_unit_id' => $this->blockA->id, 'title' => 'Prune block A', 'kind' => 'general', 'due_on' => now()->toDateString()]);
        Task::query()->create(['farm_id' => $this->farm->id, 'land_unit_id' => $this->blockB->id, 'title' => 'Prune block B', 'kind' => 'general', 'due_on' => now()->toDateString()]);
        $harvest = Harvest::query()->create(['farm_id' => $this->farm->id, 'crop_id' => $this->mango(), 'harvested_on' => now()->subMonth()->toDateString(), 'plant_count' => 1]);
        DB::table('harvest_plants')->insert(['harvest_id' => $harvest->id, 'plant_id' => $tree]);
        tenancy()->end();

        DB::table('plant_notes')->insert([...$this->base(), 'plant_id' => $tree, 'observed_on' => now()->subDays(3)->toDateString(), 'body' => 'Leaves curling']);
        DB::table('plant_notes')->insert([...$this->base(), 'plant_id' => $otherTree, 'observed_on' => now()->subDays(3)->toDateString(), 'body' => 'Other tree']);
    }

    #[Test]
    public function a_tree_case_shows_the_history_of_the_tree_and_its_area_by_category(): void
    {
        $tree = $this->plant($this->blockA);
        $otherTree = $this->plant($this->blockB, 44.2001);
        $this->fieldWork($tree, $otherTree);
        $earlier = $this->report(['target' => 'plants', 'plant_ids' => [$tree], 'description' => 'Black spots']);
        $earlier->forceFill(['opened_at' => now()->subMonths(2)])->save();
        $case = $this->report(['target' => 'plants', 'plant_ids' => [$tree]]);

        $history = app(FieldHistory::class)->forCase($case);

        $this->assertSame(FieldHistory::CATEGORIES, array_keys($history));
        $fertilizer = collect($history['fertilizer']['entries']);
        $this->assertSame(['Block A', __('history.whole_farm')], $fertilizer->pluck('area')->sort()->values()->all(), 'its block and the whole farm, not block B or older than a year');
        $this->assertSame(['Pump A'], collect($history['irrigation']['entries'])->where('kind', 'equipment')->pluck('title')->values()->all());
        $this->assertTrue(collect($history['irrigation']['entries'])->firstWhere('kind', 'equipment')['warning'], 'a pump that needs repair is flagged');
        $this->assertSame(['Prune block A'], collect($history['tasks']['entries'])->pluck('title')->all());
        $this->assertSame(1, $history['treatments']['count']);
        $this->assertStringContainsString($earlier->reference(), $history['treatments']['entries'][0]['title']);
        $this->assertSame(1, $history['harvests']['count']);
        $this->assertSame(['Leaves curling'], collect($history['notes']['entries'])->pluck('body')->all());
    }

    #[Test]
    public function an_area_case_covers_the_areas_inside_it(): void
    {
        $tree = $this->plant($this->blockA);
        $otherTree = $this->plant($this->blockB, 44.2001);
        $this->fieldWork($tree, $otherTree);
        $case = $this->report(['target' => 'area', 'land_unit_id' => $this->field->id, 'crop_id' => $this->mango()]);

        $history = app(FieldHistory::class)->forCase($case);

        $this->assertSame(3, $history['fertilizer']['count']);
        $this->assertSame(['Pump A', 'Pump B'], collect($history['irrigation']['entries'])->where('kind', 'equipment')->pluck('title')->sort()->values()->all());
        $this->assertSame(2, $history['tasks']['count']);
        $this->assertSame(2, $history['notes']['count'], 'notes of the trees inside the area');
    }

    #[Test]
    public function the_doctor_sees_the_history_tabs_on_the_case_page(): void
    {
        $tree = $this->plant($this->blockA);
        $this->fieldWork($tree, $this->plant($this->blockB, 44.2001));
        $case = $this->report(['target' => 'plants', 'plant_ids' => [$tree]]);
        $case->forceFill(['assigned_to' => $this->doctor->id])->save();

        $this->actingAs($this->doctor);
        Filament::setCurrentPanel(Filament::getPanel('doctor'));
        Filament::setTenant($this->organization);
        tenancy()->initialize($this->organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);

        Livewire::test(ViewHealthCase::class, ['record' => $case->id])
            ->assertOk()
            ->assertSee(__('history.title'))
            ->assertSee(__('history.categories.irrigation'))
            ->assertSee('Pump A')
            ->assertSee('Prune block A')
            ->assertDontSee('Prune block B');
    }

    #[Test]
    public function the_tree_card_lists_health_cases_and_tasks_of_the_tree_and_its_area(): void
    {
        $tree = $this->plant($this->blockA);
        $this->fieldWork($tree, $this->plant($this->blockB, 44.2001));
        $case = $this->report(['target' => 'plants', 'plant_ids' => [$tree]]);

        $timeline = collect($this->actingAs($this->owner)->getJson("/farms/{$this->farm->id}/plants/{$tree}/timeline")->assertOk()->json('timeline'));

        $this->assertStringContainsString($case->reference(), $timeline->firstWhere('type', 'treatment')['title']);
        $this->assertSame(['Prune block A'], $timeline->where('type', 'task')->pluck('title')->values()->all());
    }

    #[Test]
    public function a_fertilizer_plan_shows_on_a_case_before_anything_is_applied(): void
    {
        $tree = $this->plant($this->blockA);
        tenancy()->initialize($this->organization);
        $item = InventoryItem::query()->create(['name' => 'Potash', 'type' => 'fertilizer', 'dimension' => 'mass', 'default_unit' => 'kg']);
        $plan = function (string $name, ?LandUnit $unit, array $attributes = []) use ($item): void {
            $plan = FertilizationPlan::query()->create(['farm_id' => $this->farm->id, 'crop_id' => $this->mango(), 'name' => $name, ...$attributes]);
            $plan->lines()->create(['item_id' => $item->id, 'method' => 'soil', 'timing' => 'Monthly', 'sort' => 0])
                ->amounts()->create(['land_unit_id' => $unit?->id, 'quantity' => 25, 'unit' => 'kg']);
        };
        $plan('Block A plan', $this->blockA);
        $plan('Farm plan', null);
        $plan('Block B plan', $this->blockB);
        $plan('Old plan', $this->blockA, ['is_active' => false]);
        $plan('Banana plan', $this->blockA, ['crop_id' => Crop::query()->where('code', 'banana')->value('id')]);
        tenancy()->end();

        $entries = collect(app(FieldHistory::class)->forCase($this->report(['target' => 'plants', 'plant_ids' => [$tree]]))['fertilizer']['entries']);

        $this->assertSame([__('history.plan_in_effect', ['name' => 'Block A plan']), __('history.plan_in_effect', ['name' => 'Farm plan'])], $entries->pluck('title')->sort()->values()->all());
        $blockPlan = $entries->firstWhere('area', 'Block A');
        $this->assertSame(__('enums.approval_state.not_approved'), $blockPlan['details'][0]);
        $this->assertStringContainsString('Potash', $blockPlan['details'][1]);
        $this->assertStringContainsString('25 كغ', $blockPlan['details'][1]);
    }

    #[Test]
    public function stems_and_desuckering_show_on_cases_of_crops_that_grow_in_mats_only(): void
    {
        $banana = Crop::query()->withoutGlobalScopes()->where('code', 'banana')->value('id');
        $mats = array_map(fn (float $lon) => $this->actingAs($this->owner)->postJson("/farms/{$this->farm->id}/plants", [
            'longitude' => $lon, 'latitude' => 15.35, 'crop_id' => $banana, 'land_unit_id' => $this->blockA->id, 'planted_at' => now()->subYears(2)->toDateString(),
        ])->assertCreated()->json('plant.id'), [44.2, 44.2001]);
        $this->postJson("/farms/{$this->farm->id}/desuckerings", ['plant_ids' => $mats, 'done_on' => now()->subDay()->toDateString(), 'removed_count' => 3])->assertCreated();

        $service = app(FieldHistory::class);
        $area = $this->report(['target' => 'area', 'land_unit_id' => $this->blockA->id]);
        $stems = $service->forCase($area)['stems'];
        $this->assertSame(1, $stems['count'], 'one round over two mats is shown once; the old mothers are outside the 12 months');
        $this->assertSame(__('messages.desucker_history_count', ['count' => 3]), $stems['entries'][0]['title']);
        $this->assertSame([__('history.trees', ['count' => 2])], $stems['entries'][0]['details']);

        $banana = $this->report(['target' => 'plants', 'plant_ids' => [$mats[0]]]);
        $this->assertContains('stems', $service->categoriesFor($banana, $service->forCase($banana)));
        $mango = $this->report(['target' => 'plants', 'plant_ids' => [$this->plant($this->blockB, 44.2002)]]);
        $this->assertNotContains('stems', $service->categoriesFor($mango, $service->forCase($mango)));
    }

    #[Test]
    public function the_case_page_in_the_web_app_shows_the_categories_and_links_each_role_to_their_panel(): void
    {
        $engineer = $this->memberOf($this->organization, Role::AgriEngineer, [], ['membership_type' => 'consultant', 'expires_at' => now()->addMonth()]);
        $worker = $this->memberOf($this->organization, Role::Supervisor);
        foreach ([$engineer, $worker] as $user) {
            $this->farm->users()->attach($user->id, ['id' => (string) Str::uuid7()]);
        }
        $workerMembership = Membership::query()
            ->where('organization_id', $this->organization->id)
            ->where('user_id', $worker->id)
            ->firstOrFail();
        app(Members::class)->savePermissions($workerMembership, [
            Permission::HealthCasesView->value => ['allowed' => false],
        ], $this->owner);
        $tree = $this->plant($this->blockA);
        $this->fieldWork($tree, $this->plant($this->blockB, 44.2001));
        $case = $this->report(['target' => 'plants', 'plant_ids' => [$tree]]);
        $case->forceFill(['opened_by' => $worker->id])->save();
        $page = fn (User $user) => $this->actingAs($user)->get("/farms/{$this->farm->id}/cases/{$case->id}")->assertOk()->viewData('page')['props'];

        $doctor = $page($this->doctor);
        $this->assertStringContainsString('/doctor/', $doctor['panel_url']);
        $history = collect($doctor['history'])->keyBy('key');
        $this->assertSame(2, $history['fertilizer']['count']);
        $this->assertFalse($history->has('stems'));

        // Without the Agricultural Engineer add-on there is no engineer panel to open.
        $this->assertNull($page($engineer)['panel_url']);
        $this->assertNotNull($page($engineer)['history']);
        Subscription::query()->withoutGlobalScopes()->where('farm_id', $this->farm->id)->firstOrFail()
            ->addons()->attach(Addon::query()->where('code', 'agri_engineer')->value('id'), ['id' => (string) Str::uuid7()]);
        app(Entitlements::class)->flush();
        $this->assertStringContainsString("/engineer/{$this->organization->slug}/health-cases/{$case->id}", $page($engineer)['panel_url']);

        $this->assertNull($page($worker)['history'], 'people who only see their own reports do not get the field history');
    }
}

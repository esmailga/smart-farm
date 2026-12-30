<?php

namespace Tests\Feature\Analytics;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\PermissionScope;
use App\Domains\Access\Enums\Role;
use App\Domains\Analytics\Models\FarmCost;
use App\Domains\Analytics\Services\CostAnalysis;
use App\Domains\Analytics\Services\Dashboard\FarmDashboard;
use App\Domains\Analytics\Services\SeasonFacts;
use App\Domains\Billing\Models\Addon;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Billing\Services\FarmBillingStatus;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Harvest\Services\HarvestLots;
use App\Domains\Inventory\Enums\MovementType;
use App\Domains\Inventory\Models\Harvest;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\HarvestRecorder;
use App\Domains\Inventory\Services\InventoryLedger;
use App\Domains\Tenancy\Models\Membership;
use App\Domains\Tenancy\Models\Organization;
use App\Domains\Tenancy\Services\Members;
use App\Filament\Org\Widgets\FarmFigures;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** The figures on the first page of owners and managers, each worked out by hand from the test's records. */
class DashboardTest extends TestCase
{
    private const ALL_ADDONS = ['advanced_analytics', 'agri_doctor', 'fruit_tracking', 'satellite_imagery', 'agri_engineer'];

    private Organization $organization;

    /** Has every add-on. */
    private Farm $north;

    /** Has the basic package only. */
    private Farm $south;

    private User $owner;

    private Warehouse $store;

    private LandUnit $field;

    private LandUnit $yard;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-10 09:00:00');
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create(['currency' => 'YER']);
        $this->north = $this->farmFor($this->organization, ['name' => 'Al Shamal', 'timezone' => 'Asia/Aden']);
        $this->south = $this->farmFor($this->organization, ['name' => 'Janub', 'timezone' => 'Asia/Aden']);
        $this->subscribe($this->north, 'basic', self::ALL_ADDONS);
        $this->subscribe($this->south);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner);
        tenancy()->initialize($this->organization);
        $this->store = Warehouse::query()->create(['name' => 'Store']);
        $this->field = $this->area($this->north, 'Field', 10);
        $this->yard = $this->area($this->south, 'Yard', 5);
    }

    private function area(Farm $farm, string $name, int $trees = 0, ?LandUnit $parent = null): LandUnit
    {
        $unit = LandUnit::query()->create(['farm_id' => $farm->id, 'type' => $parent ? 'section' : 'block', 'name' => $name, 'parent_id' => $parent?->id]);
        for ($i = 1; $i <= $trees; $i++) {
            Plant::query()->create(['farm_id' => $farm->id, 'land_unit_id' => $unit->id, 'crop_id' => $this->mango(), 'row_no' => 1, 'position_no' => $i]);
        }

        return $unit;
    }

    private function mango(): string
    {
        return Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', 'mango')->value('id');
    }

    private function harvest(LandUnit $area, string $on, float $kg): Harvest
    {
        return app(HarvestRecorder::class)->record(Farm::query()->findOrFail($area->farm_id), [
            'harvested_on' => $on, 'land_unit_id' => $area->id, 'crop_id' => $this->mango(),
            'lots' => [['quantity' => $kg, 'unit' => 'kg', 'warehouse_id' => $this->store->id]],
        ]);
    }

    private function insert(string $table, array $values, ?Farm $farm = null): string
    {
        $id = (string) Str::uuid7();
        DB::table($table)->insert(['id' => $id, 'organization_id' => $this->organization->id, 'farm_id' => ($farm ?? $this->north)->id, 'created_at' => now(), 'updated_at' => now(), ...$values]);

        return $id;
    }

    private function task(string $due, string $status = 'open', ?string $done = null, string $kind = 'general', ?Farm $farm = null): void
    {
        $this->insert('tasks', ['title' => 'Task', 'kind' => $kind, 'due_on' => $due, 'status' => $status, 'completed_at' => $done], $farm);
    }

    private function healthCase(array $values, ?Farm $farm = null): string
    {
        return $this->insert('health_cases', ['number' => random_int(1, 1_000_000), 'target' => 'plants', 'source' => 'worker', 'status' => 'open', 'severity' => 'moderate', 'priority' => 'normal', 'opened_at' => now()->subDays(10), ...$values], $farm);
    }

    /** @return array<string, mixed> */
    private function figures(?User $user = null, ?Farm $only = null): array
    {
        foreach ([SeasonFacts::class, Entitlements::class, FarmBillingStatus::class] as $service) {
            app($service)->flush();
        }
        $dashboard = app(FarmDashboard::class);
        $scope = $dashboard->scopes($user ?? $this->owner)[0];

        return $dashboard->for($user ?? $this->owner, $scope['organization'], $only ? $scope['farms']->where('id', $only->id)->values() : $scope['farms']);
    }

    #[Test]
    public function harvest_is_compared_with_the_same_days_a_year_before(): void
    {
        $this->harvest($this->field, '2026-06-15', 100);
        $this->harvest($this->field, '2026-12-10', 20);
        $this->harvest($this->field, '2025-12-10', 80);
        $this->harvest($this->field, '2025-12-11', 500); // later in the year than today
        $this->harvest($this->yard, '2026-06-20', 30);
        $this->harvest($this->yard, '2026-06-21', 999)->forceFill(['cancelled_at' => now()])->save();

        $harvest = $this->figures()['blocks']['harvest'];
        $this->assertSame([150.0, 80.0], [$harvest['kg'], $harvest['kg_before']]);
        $this->assertSame([150.0, 80.0], [$harvest['crops'][0]['kg'], $harvest['crops'][0]['kg_before']]);
        $months = array_column($harvest['months'], 'kg', 'month');
        $this->assertCount(12, $months);
        $this->assertSame([130.0, 20.0, 150.0], [$months['2026-06'], $months['2026-12'], array_sum($months)]);
        $this->assertFalse($harvest['partial']);

        $this->assertSame(30.0, $this->figures(only: $this->south)['blocks']['harvest']['kg']);
    }

    #[Test]
    public function tasks_are_judged_on_the_farms_own_day(): void
    {
        $this->travelTo('2026-12-10 22:00:00'); // already the 11th in Aden
        $this->task('2026-12-10');                                            // late since midnight there
        $this->task('2026-12-11');                                            // due today
        $this->task('2026-12-09', 'done', '2026-12-09 20:30:00');             // 23:30 on the 9th
        $this->task('2026-12-09', 'done', '2026-12-09 21:30:00');             // 00:30 on the 10th
        $this->task('2026-12-08', 'cancelled');
        $this->task('2026-11-10', 'done', '2026-11-10 08:00:00');             // more than 30 days ago
        $this->task('2026-12-01', kind: 'irrigation', farm: $this->south);
        $this->task('2026-12-01', 'done', '2026-12-01 08:00:00', 'fertilizer');

        $blocks = $this->figures()['blocks'];
        $this->assertSame(['open' => 3, 'late' => 2, 'days' => 30, 'due' => 5, 'on_time' => 2, 'not_done' => 2, 'done_late' => 1], array_diff_key($blocks['tasks'], ['farms' => 1, 'partial' => 1]));
        // The engineer's figures leave out the farm without the add-on.
        $this->assertSame([1, 1], [$blocks['engineer']['fertilizing']['due'], $blocks['engineer']['fertilizing']['on_time']]);
        $this->assertSame(0, $blocks['engineer']['watering']['due']);
        $this->assertSame([['Al Shamal'], true], [$blocks['engineer']['farms'], $blocks['engineer']['partial']]);
    }

    #[Test]
    public function living_and_sick_plants_are_counted_once(): void
    {
        $plants = Plant::query()->where('land_unit_id', $this->field->id)->orderBy('position_no')->get();
        $plants[0]->forceFill(['status' => 'dead'])->save();
        $plants[1]->forceFill(['status' => 'under_treatment'])->save();
        $inner = $this->area($this->north, 'Inner', 3, $this->field);
        $chosen = $this->healthCase(['severity' => 'severe', 'land_unit_id' => $this->field->id]);
        foreach ([$plants[0], $plants[1], $plants[2]] as $plant) { // the first one is dead
            DB::table('health_case_plants')->insert(['health_case_id' => $chosen, 'plant_id' => $plant->id]);
        }
        $this->healthCase(['land_unit_id' => $inner->id, 'crop_id' => $this->mango()]);
        $this->healthCase(['land_unit_id' => $inner->id]);                                 // the same three again
        $this->healthCase(['land_unit_id' => $this->yard->id, 'status' => 'closed'], $this->south);

        $blocks = $this->figures()['blocks'];
        $this->assertSame([17, 16, 1], [$blocks['plants']['living'], $blocks['plants']['healthy'], $blocks['plants']['under_treatment']]);
        $this->assertSame([3, 5], [$blocks['health']['open'], $blocks['health']['plants']]);
        $this->assertSame(['severe' => 1, 'moderate' => 2], array_column($blocks['health']['severities'], 'count', 'id'));
    }

    #[Test]
    public function money_is_the_same_as_on_the_costs_page(): void
    {
        $lot = $this->harvest($this->field, '2026-06-15', 100)->lots()->firstOrFail();
        $this->harvest($this->yard, '2026-06-15', 40);
        app(HarvestLots::class)->takeOut($lot, ['type' => 'sale', 'quantity' => 60, 'unit' => 'kg', 'total_price' => 30000, 'occurred_at' => '2026-07-01']);
        app(HarvestLots::class)->takeOut($lot, ['type' => 'sale', 'quantity' => 10, 'unit' => 'kg', 'occurred_at' => '2026-07-02']);
        $cost = fn (Farm $farm, int $amount, string $on, string $category) => FarmCost::query()->create(['farm_id' => $farm->id, 'currency' => 'YER', 'category' => $category, 'amount' => $amount, 'spent_on' => $on]);
        $cost($this->north, 6000, '2026-03-01', 'labour');
        $cost($this->north, 1500, '2026-04-01', 'water');
        $cost($this->north, 9999, '2025-04-01', 'water');  // last season
        $cost($this->south, 7777, '2026-03-01', 'labour'); // no Advanced Analytics

        $money = $this->figures()['blocks']['money'];
        $this->assertSame([30000.0, 7500.0, 22500.0, 75.0], [$money['sales'], $money['cost'], $money['profit'], $money['cost_per_kg']]);
        $this->assertSame(['labour' => 6000.0, 'water' => 1500.0], array_column($money['categories'], 'amount', 'id'));
        $this->assertSame([10.0, [__('enums.cost_category.fuel')]], [$money['unpriced_kg'], $money['uncounted']]);
        $this->assertSame([['Al Shamal'], true], [$money['farms'], $money['partial']]);
        $page = app(CostAnalysis::class)->for($this->north, 'year:2026')['totals'];
        $this->assertSame([$page['revenue'], $page['cost'], $page['profit'], $page['cost_per_kg']], [$money['sales'], $money['cost'], $money['profit'], $money['cost_per_kg']]);
    }

    #[Test]
    public function yield_counts_living_trees_and_the_forecast_covers_each_area(): void
    {
        Plant::query()->where('land_unit_id', $this->field->id)->limit(2)->get()->each(fn (Plant $p) => $p->forceFill(['status' => 'dead'])->save());
        $this->harvest($this->field, '2024-06-15', 80);
        $this->harvest($this->field, '2025-06-15', 160);
        $this->harvest($this->field, '2026-06-15', 40);
        $this->harvest($this->yard, '2026-06-15', 999);

        $crops = $this->figures()['blocks']['crops'];
        $this->assertCount(1, $crops['rows']);
        $row = $crops['rows'][0];
        $this->assertSame(['tree', 40.0, 5.0, 160.0, 20.0], [$row['per'], $row['kg'], $row['rate'], $row['last_kg'], $row['last_rate']]);
        // The newest season counts 1, the one before it 0.6.
        $this->assertEqualsWithDelta((160 + 0.6 * 80) / 1.6, $row['forecast'], 0.05);
        $this->assertSame([1, 1], [$row['covered'], $row['areas']]);
    }

    #[Test]
    public function greenness_counts_each_area_once_by_its_size(): void
    {
        $inner = $this->area($this->north, 'Inner', 0, $this->field);
        $other = $this->area($this->north, 'Other');
        $scene = function (string $on, array $stats, bool $checked = false, bool $usable = true): string {
            $id = $this->insert('imagery_scenes', ['scene_key' => $on, 'acquired_at' => $on.' 07:00:00', 'acquired_on' => $on, 'usable' => $usable, 'weak_spots_checked' => $checked]);
            foreach ($stats as [$unit, $mean, $pixels]) {
                $this->insert('imagery_stats', ['land_unit_id' => $unit->id, 'imagery_scene_id' => $id, 'acquired_on' => $on, 'index' => 'ndvi', 'mean' => $mean, 'pixels' => $pixels]);
            }

            return $id;
        };
        $scene('2026-10-01', [[$this->field, 0.4, 100], [$other, 0.8, 300]]);
        $scene('2026-11-01', [[$this->field, 0.1, 100]]);                                  // not comparable: one area only
        $scene('2026-12-05', [[$this->field, 0.1, 100], [$other, 0.1, 300]], usable: false);
        $latest = $scene('2026-12-01', [[$this->field, 0.6, 100], [$inner, 0.1, 50], [$other, 0.7, 300]], checked: true);
        foreach ([[$this->field, 100], [$other, 50], [$inner, 70]] as [$unit, $m2]) {
            DB::statement("INSERT INTO imagery_weak_spots (id, organization_id, farm_id, land_unit_id, imagery_scene_id, index, geometry, area_m2, value, usual, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, 'ndvi', ST_MakeEnvelope(44.2, 15.35, 44.201, 15.351, 4326), ?, 0.2, 0.5, now(), now())", [(string) Str::uuid7(), $this->organization->id, $this->north->id, $unit->id, $latest, $m2]);
        }

        $row = $this->figures()['blocks']['satellite']['rows'];
        $this->assertCount(1, $row);
        $this->assertSame(['2026-12-01', 0.675, '2026-10-01', 0.7], [$row[0]['on'], $row[0]['value'], $row[0]['before_on'], $row[0]['before']]);
        // Weak spots of the field and the other area; the inner one is part of the field.
        $this->assertSame([2, 150], [$row[0]['weak'], $row[0]['weak_m2']]);
        $this->assertSame([['on' => '2026-10-01', 'value' => 0.7], ['on' => '2026-12-01', 'value' => 0.675]], $row[0]['history']);
    }

    #[Test]
    public function fruit_in_an_area_is_never_counted_twice(): void
    {
        $inner = $this->area($this->north, 'Inner', 2, $this->field);
        $other = $this->area($this->north, 'Other', 3);
        $count = fn (string $on, int $total, array $values) => $this->insert('fruit_counts', ['crop_id' => $this->mango(), 'stage' => 'young', 'method' => 'full', 'counted_on' => $on, 'count' => $total, 'estimated_total' => $total, ...$values]);
        $count('2026-04-01', 5000, ['land_unit_id' => $this->field->id, 'plants_total' => 12]);
        $count('2026-05-01', 3000, ['land_unit_id' => $this->field->id, 'plants_total' => 12]);
        $count('2026-04-15', 900, ['land_unit_id' => $inner->id, 'plants_total' => 2]);   // inside the field
        $count('2026-05-20', 7000, ['land_unit_id' => $other->id, 'stage' => 'flower']);
        $count('2025-05-01', 8000, ['land_unit_id' => $other->id]);                       // last season
        $trees = Plant::query()->where('land_unit_id', $other->id)->orderBy('position_no')->pluck('id');
        $count('2026-05-02', 40, ['plant_id' => $trees[0]]);
        $count('2026-05-09', 30, ['plant_id' => $trees[0]]);
        $count('2026-05-03', 25, ['plant_id' => $trees[1]]);
        $count('2026-05-03', 99, ['plant_id' => Plant::query()->where('land_unit_id', $inner->id)->value('id')]); // in the counted field

        $rows = $this->figures()['blocks']['fruit']['rows'];
        $this->assertCount(1, $rows);
        $this->assertSame([3055, 14, '2026-05-01', '2026-05-09'], [$rows[0]['fruit'], $rows[0]['trees'], $rows[0]['from'], $rows[0]['to']]);
    }

    #[Test]
    public function treatments_outcomes_and_plans_come_from_farms_with_the_add_on(): void
    {
        foreach ([[$this->north, 'signed'], [$this->north, 'draft'], [$this->south, 'signed']] as [$farm, $status]) {
            $prescription = $this->insert('prescriptions', ['health_case_id' => $this->healthCase([], $farm), 'status' => $status, 'starts_on' => '2026-12-01'], $farm);
            foreach (['2026-12-09' => 'pending', '2026-12-08' => 'applied', '2026-12-10' => 'pending', '2026-12-17' => 'pending', '2026-12-18' => 'pending'] as $due => $state) {
                DB::table('prescription_applications')->insert(['id' => (string) Str::uuid7(), 'prescription_id' => $prescription, 'sequence' => (int) substr($due, -2), 'due_on' => $due, 'status' => $state]);
            }
        }
        $closed = fn (string $outcome, int $ago, int $took, ?Farm $farm = null) => $this->healthCase(['status' => 'closed', 'outcome' => $outcome, 'closed_at' => now()->subDays($ago), 'opened_at' => now()->subDays($ago + $took)], $farm);
        $closed('resolved', 5, 10);
        $closed('resolved', 6, 20);
        $closed('plants_lost', 7, 3);
        $closed('resolved', 91, 100);
        $closed('resolved', 5, 100, $this->south);
        foreach ([[], ['approved_at' => now()], ['approved_at' => now()->subDay(), 'changed_after_approval_at' => now()], ['is_active' => false]] as $values) {
            $this->insert('fertilization_plans', ['crop_id' => $this->mango(), 'name' => 'Plan', ...$values]);
        }

        $blocks = $this->figures()['blocks'];
        $this->assertSame([2, 1, 3, 11.0], [$blocks['doctor']['due'], $blocks['doctor']['late'], $blocks['doctor']['closed'], $blocks['doctor']['days_to_close']]);
        $this->assertSame(['resolved' => 2, 'plants_lost' => 1], array_column($blocks['doctor']['outcomes'], 'count', 'id'));
        $this->assertSame(2, $blocks['engineer']['plans']);
    }

    #[Test]
    public function stock_and_limits_match_what_is_kept_and_used(): void
    {
        $item = function (string $name, ?float $level, float $kg, bool $active = true): void {
            $item = InventoryItem::query()->create(['type' => 'fertilizer', 'name' => $name, 'dimension' => 'mass', 'default_unit' => 'kg', 'reorder_level' => $level, 'is_active' => $active]);
            if ($kg > 0) {
                app(InventoryLedger::class)->record($this->store, $item, MovementType::Purchase, ['quantity' => $kg, 'unit' => 'kg', 'total_cost' => 1, 'occurred_at' => '2026-01-01']);
            }
        };
        $item('A at the level', 50, 50);
        $item('B above it', 50, 51);
        $item('C never bought', 5, 0);
        $item('D without a level', null, 0);
        $item('E not in use', 5, 0, false);
        $figures = $this->figures();
        $this->assertSame([2, 3, ['A at the level', 'C never bought']], [$figures['stock']['count'], $figures['stock']['watched'], array_column($figures['stock']['items'], 'name')]);

        $plan = collect($figures['plans'])->keyBy('farm');
        $this->assertSame(['active', 10], [$plan['Al Shamal']['state'], $plan['Al Shamal']['plants']['used']]);
        $this->assertCount(5, $plan['Al Shamal']['addons']);
        $this->assertSame([], $plan['Janub']['addons']);
        $this->assertSame('2027-01-10', $plan['Janub']['ends_on']);
        // Every add-on is missing on one farm, and only the owner is told.
        $this->assertCount(5, $figures['missing']);
        $this->assertSame([['Janub']], array_values(array_unique(array_column($figures['missing'], 'farms'), SORT_REGULAR)));
        $this->assertSame([], $this->figures(only: $this->north)['missing']);
    }

    #[Test]
    public function each_block_needs_the_package_or_its_add_on(): void
    {
        $basic = ['harvest', 'tasks', 'health', 'plants'];
        $this->assertSame($basic, array_keys($this->figures(only: $this->south)['blocks']));
        foreach (['advanced_analytics' => ['money', 'crops'], 'agri_doctor' => ['doctor'], 'fruit_tracking' => ['fruit'], 'satellite_imagery' => ['satellite'], 'agri_engineer' => ['engineer']] as $code => $opens) {
            $subscription = Subscription::query()->where('farm_id', $this->south->id)->firstOrFail();
            $subscription->addons()->sync([Addon::query()->where('code', $code)->value('id') => ['id' => (string) Str::uuid7()]]);
            $figures = $this->figures(only: $this->south);
            $this->assertEqualsCanonicalizing([...$basic, ...$opens], array_keys($figures['blocks']), $code);
            $this->assertCount(4, $figures['missing'], $code);
        }

        // Once the plan has ended the farm can still be looked at, but not with its add-ons.
        Subscription::query()->where('farm_id', $this->south->id)->update(['status' => 'expired', 'ends_at' => now()->subDay()]);
        $figures = $this->figures(only: $this->south);
        $this->assertSame($basic, array_keys($figures['blocks']));
        $this->assertSame('expired', $figures['plans'][0]['state']);
    }

    #[Test]
    public function managers_see_what_they_may_and_nobody_else_sees_figures(): void
    {
        $manager = $this->memberOf($this->organization, Role::FarmManager);
        $this->assertArrayHasKey('money', $this->figures($manager)['blocks']);
        $membership = Membership::query()->where('organization_id', $this->organization->id)->where('user_id', $manager->id)->firstOrFail();
        app(Members::class)->savePermissions($membership, [
            Permission::CostsView->value => ['allowed' => false, 'scope' => PermissionScope::AssignedFarms->value],
            Permission::InventoryView->value => ['allowed' => false, 'scope' => PermissionScope::AssignedFarms->value],
        ], $this->owner);
        $figures = $this->figures($manager->fresh());
        $this->assertArrayNotHasKey('money', $figures['blocks']);
        $this->assertArrayHasKey('crops', $figures['blocks']);
        // Buying is the owner's business.
        $this->assertSame([null, [], null], [$figures['stock'], $figures['missing'], $figures['urls']['billing']]);

        foreach ([Role::Worker, Role::Viewer, Role::AgriDoctor] as $role) {
            $user = $this->memberOf($this->organization, $role);
            $this->north->users()->attach($user->id, ['id' => (string) Str::uuid7()]);
            $this->assertSame([], app(FarmDashboard::class)->scopes($user), $role->value);
        }
        $this->assertSame([], app(FarmDashboard::class)->scopes($this->memberOf(Organization::factory()->create(), Role::OrgOwner)));
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_page_opens_for_all_farms_or_one(string $locale): void
    {
        $this->harvest($this->field, '2026-06-15', 100);
        $this->harvest($this->yard, '2026-06-15', 30);
        $foreign = $this->farmFor(Organization::factory()->create());
        $this->owner->forceFill(['locale' => $locale])->save();
        tenancy()->end();
        $this->actingAs($this->owner->fresh());

        $this->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page->component('Dashboard')->missing('analytics')
            ->has('scopes.0.farms', 2)->where('chosen', ['organization' => $this->organization->id, 'farm' => null])
            ->loadDeferredProps(fn ($page) => $page->where('analytics.blocks.harvest.kg', 130)->where('analytics.currency', trans('billing.currencies.YER', [], $locale))
                ->where('analytics.plans.0.state_label', trans('billing.state.active', [], $locale))));
        $this->get('/dashboard?farm='.$this->south->id)->assertInertia(fn ($page) => $page->where('chosen.farm', $this->south->id)
            ->loadDeferredProps(fn ($page) => $page->where('analytics.blocks.harvest.kg', 30)->missing('analytics.blocks.money')));
        // Another organization's farm is not opened.
        $this->get('/dashboard?farm='.$foreign->id)->assertInertia(fn ($page) => $page->where('chosen.farm', null));

        $supervisor = $this->memberOf($this->organization, Role::Supervisor, ['locale' => $locale]);
        $this->actingAs($supervisor)->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page->where('chosen', null)->where('analytics', null)->has('scopes', 0));
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_organization_panel_shows_the_same_figures(string $locale): void
    {
        $this->harvest($this->field, '2026-06-15', 100);
        $this->harvest($this->yard, '2026-06-15', 30);
        $foreign = $this->farmFor(Organization::factory()->create());
        app()->setLocale($locale);
        $expected = [null => $this->figures(), $this->north->id => $this->figures(only: $this->north), $this->south->id => $this->figures(only: $this->south)];

        $this->onPanel($this->owner);
        $widget = Livewire::test(FarmFigures::class)->assertOk()->assertSee('Al Shamal')->assertSee('Janub');
        foreach ($expected as $farm => $figures) {
            $answer = $widget->call('figures', $farm ?: null)->effects['returns'][0];
            $this->assertEquals(json_decode(json_encode($figures), true), json_decode(json_encode($answer['data']), true));
            $this->assertSame($farm ?: null, $answer['chosen']['farm']);
            $this->assertSame($farm !== '', $answer['links'] !== []);
        }
        // Farms with different add-ons: a block adds up only those that have its add-on, and names them.
        $this->assertSame([['Al Shamal'], true], [$expected['']['blocks']['money']['farms'], $expected['']['blocks']['money']['partial']]);
        $this->assertSame([['Al Shamal', 'Janub'], false], [$expected['']['blocks']['harvest']['farms'], $expected['']['blocks']['harvest']['partial']]);
        // Another organization's farm is not opened.
        $widget->call('figures', $foreign->id)->assertNotFound();
    }

    #[Test]
    public function only_owners_and_managers_see_the_figures_in_the_panel(): void
    {
        foreach (Role::cases() as $role) {
            $user = $this->memberOf($this->organization, $role);
            $this->north->users()->attach($user->id, ['id' => (string) Str::uuid7()]);
            $this->onPanel($user);
            $sees = in_array($role, [Role::OrgOwner, Role::FarmManager], true);
            $this->assertSame($sees, FarmFigures::canView(), $role->value);
            if ($role === Role::Worker) {
                $this->get("/org/{$this->organization->slug}")->assertForbidden();

                continue;
            }
            $page = $this->get("/org/{$this->organization->slug}")->assertOk();
            $sees ? $page->assertSee('data-farm-figures', false) : $page->assertDontSee('data-farm-figures', false);
        }
    }

    private function onPanel(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('org'));
        Filament::setTenant($this->organization);
        tenancy()->initialize($this->organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);
    }
}

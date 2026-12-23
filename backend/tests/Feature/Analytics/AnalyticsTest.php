<?php

namespace Tests\Feature\Analytics;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\PermissionScope;
use App\Domains\Access\Enums\Role;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Models\MeasurementRange;
use App\Domains\Analytics\Models\AnalyticsReport;
use App\Domains\Analytics\Models\FarmCost;
use App\Domains\Analytics\Notifications\ReportReady;
use App\Domains\Analytics\Services\CostAnalysis;
use App\Domains\Analytics\Services\DiseaseAnalysis;
use App\Domains\Analytics\Services\FertilizerEffect;
use App\Domains\Analytics\Services\GrowingConditions;
use App\Domains\Analytics\Services\SeasonFacts;
use App\Domains\Analytics\Services\SoilAnalysis;
use App\Domains\Analytics\Services\YieldAnalysis;
use App\Domains\Billing\Models\Addon;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Fertilization\Services\FertilizerRecorder;
use App\Domains\Harvest\Services\HarvestLots;
use App\Domains\Inventory\Enums\MovementType;
use App\Domains\Inventory\Models\Harvest;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\HarvestRecorder;
use App\Domains\Inventory\Services\InventoryLedger;
use App\Domains\Irrigation\Services\WateringRecorder;
use App\Domains\Tenancy\Models\Membership;
use App\Domains\Tenancy\Models\Organization;
use App\Domains\Tenancy\Services\Members;
use App\Filament\Org\Resources\FarmCostResource;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Every figure here can be worked out by hand from the records made in the test. */
class AnalyticsTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $owner;

    private User $manager;

    private User $viewer;

    private Warehouse $store;

    private InventoryItem $urea;

    private InventoryItem $potash;

    private ?Subscription $subscription = null;

    /** @var array<string, LandUnit> */
    private array $blocks = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-10 09:00:00');
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create(['default_locale' => 'ar', 'currency' => 'YER']);
        $this->farm = $this->farmFor($this->organization, ['area_m2' => 60000, 'timezone' => 'Asia/Aden']);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner);
        $this->manager = $this->memberOf($this->organization, Role::FarmManager);
        $this->viewer = $this->memberOf($this->organization, Role::Viewer);
        foreach ([$this->manager, $this->viewer] as $user) {
            $this->farm->users()->attach($user->id, ['id' => (string) Str::uuid7()]);
        }
        tenancy()->initialize($this->organization);
        foreach (['A', 'B', 'C', 'D', 'E', 'F'] as $i => $name) {
            $this->blocks[$name] = $this->block($name, 44.2 + $i * 0.002);
        }
        $this->store = Warehouse::query()->create(['name' => 'المخزن', 'farm_id' => $this->farm->id]);
        $this->urea = $this->fertilizer('يوريا', 1000, 200000); // 200 a kg
        $this->potash = $this->fertilizer('بوتاس', 1000, null);
    }

    private function crop(string $code): string
    {
        return Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->value('id');
    }

    /** One hectare with ten mango trees, 5 m apart. */
    private function block(string $name, float $lon, ?Farm $farm = null, string $crop = 'mango'): LandUnit
    {
        $farm ??= $this->farm;
        $unit = LandUnit::query()->create(['farm_id' => $farm->id, 'type' => 'block', 'name' => $name]);
        DB::statement('UPDATE land_units SET area_m2 = 10000, geometry = ST_MakeEnvelope(?, 15.35, ?, 15.351, 4326) WHERE id = ?', [$lon, $lon + 0.001, $unit->id]);
        for ($i = 1; $i <= 10; $i++) {
            $plant = Plant::query()->create(['farm_id' => $farm->id, 'land_unit_id' => $unit->id, 'crop_id' => $this->crop($crop), 'row_no' => 1, 'position_no' => $i]);
            DB::statement('UPDATE plants SET location = ST_Project(ST_SetSRID(ST_MakePoint(?::float, 15.3505), 4326)::geography, ?::float, radians(90))::geometry WHERE id = ?', [$lon, $i * 5, $plant->id]);
        }

        return $unit->fresh();
    }

    private function fertilizer(string $name, int $kg, ?int $cost): InventoryItem
    {
        $item = InventoryItem::query()->create(['type' => 'fertilizer', 'name' => $name, 'dimension' => 'mass', 'default_unit' => 'kg']);
        app(InventoryLedger::class)->record($this->store, $item, MovementType::Purchase, ['quantity' => $kg, 'unit' => 'kg', 'total_cost' => $cost, 'occurred_at' => '2024-01-01']);

        return $item;
    }

    private function harvest(string $block, string $on, float $kg, array $plants = []): Harvest
    {
        return app(HarvestRecorder::class)->record($this->farm, [
            'harvested_on' => $on, ...($plants === [] ? ['land_unit_id' => $this->blocks[$block]->id] : ['plant_ids' => $plants]), 'crop_id' => $this->crop('mango'),
            'lots' => [['quantity' => $kg, 'unit' => 'kg', 'warehouse_id' => $this->store->id]],
        ]);
    }

    private function give(InventoryItem $item, string $on, array $blocks, float $kg = 10): void
    {
        app(FertilizerRecorder::class)->record($this->farm, [
            'item_id' => $item->id, 'method' => 'soil', 'warehouse_id' => $this->store->id, 'applied_on' => $on,
            'areas' => array_map(fn (string $b) => ['land_unit_id' => $this->blocks[$b]->id, 'quantity' => $kg, 'unit' => 'kg'], $blocks),
        ]);
    }

    /** Urea on A, B and C before both harvests: 20 kg more a block in 2025 and 40 kg more in 2026. */
    private function twoSeasons(): void
    {
        foreach (['2025' => [100, 110, 120, 90, 90, 90], '2026' => [140, 150, 160, 110, 110, 110]] as $year => $kg) {
            $this->give($this->urea, "{$year}-02-01", ['A', 'B', 'C']);
            foreach (array_keys($this->blocks) as $i => $name) {
                $this->harvest($name, "{$year}-06-15", $kg[$i]);
            }
        }
    }

    private function addon(string ...$codes): void
    {
        $this->subscription ??= $this->subscribe($this->farm, 'basic', [], ['starts_at' => now()->subDay(), 'ends_at' => now()->addYear()]);
        foreach ($codes as $code) {
            $this->subscription->addons()->attach(Addon::query()->where('code', $code)->value('id'), ['id' => (string) Str::uuid7()]);
        }
        app(Entitlements::class)->flush();
    }

    private function url(string $path = ''): string
    {
        return "/farms/{$this->farm->id}/analytics".($path === '' ? '' : "/{$path}");
    }

    private function facts(): SeasonFacts
    {
        app(SeasonFacts::class)->flush();

        return app(SeasonFacts::class);
    }

    private function visit(User $user, string $path, string $locale = 'ar'): TestResponse
    {
        $this->facts();
        $user->forceFill(['locale' => $locale])->save();
        tenancy()->end();
        $response = $this->actingAs($user->fresh())->get($this->url($path));
        tenancy()->initialize($this->organization);

        return $response;
    }

    #[Test]
    public function fertilizer_is_compared_inside_each_season(): void
    {
        $this->addon();
        $this->twoSeasons();
        $r = app(FertilizerEffect::class)->compare($this->farm, ['items' => [$this->urea->id]]);
        $urea = $r['results'][0];

        $this->assertSame('tree', $r['per']);
        // Seasons first, then the average of 2 and 4 kg a tree; without it the trees gave 9 and 11.
        $this->assertEqualsWithDelta(3.0, $urea['difference'], 0.001);
        $this->assertEqualsWithDelta(30.0, $urea['percent'], 0.01);
        $this->assertSame(['2026', '2025'], array_column($urea['seasons'], 'name'));
        $this->assertEqualsWithDelta(15.0, $urea['seasons'][0]['with'], 0.001);
        $this->assertEqualsWithDelta(11.0, $urea['seasons'][0]['without'], 0.001);
        // The basic package doesn't say how sure the difference is.
        $this->assertNull($urea['p']);
        $this->assertNull($urea['confidence']);
        $this->assertNull($urea['dose']);
        $this->assertNull($urea['problem']);
    }

    #[Test]
    public function the_add_on_says_how_sure_the_difference_is(): void
    {
        $this->addon('advanced_analytics');
        $this->twoSeasons();
        $urea = app(FertilizerEffect::class)->compare($this->farm, ['items' => [$this->urea->id]])['results'][0];
        // Residuals inside seasons: 2 seasons, 12 areas, 9 degrees of freedom, and the effect differs by season.
        $this->assertSame('clear', $urea['confidence']);
        $this->assertLessThan(0.001, $urea['p']);
        $this->assertLessThan(3.0, $urea['low']);
        $this->assertGreaterThan(3.0, $urea['high']);
        $this->assertEqualsWithDelta(6.0, $urea['low'] + $urea['high'], 0.01);
    }

    #[Test]
    public function fertilizer_after_the_harvest_counts_for_the_next_one(): void
    {
        $this->addon();
        foreach (array_keys($this->blocks) as $name) {
            $this->harvest($name, '2025-06-15', 100);
            $this->harvest($name, '2026-06-15', $name === 'A' ? 200 : 100);
        }
        $this->give($this->urea, '2025-09-01', ['A']);   // for 2026
        $this->give($this->potash, '2026-08-01', ['B']); // for next year
        $results = collect(app(FertilizerEffect::class)->compare($this->farm, ['items' => [$this->urea->id, $this->potash->id]])['results'])->keyBy('id');
        $seasons = collect($results[$this->urea->id]['seasons'])->keyBy('name');
        $this->assertSame([1, 0], [$seasons['2026']['with_n'], $seasons['2025']['with_n']]);
        $this->assertEqualsWithDelta(10.0, $results[$this->urea->id]['difference'], 0.001);
        $this->assertSame('not_given', $results[$this->potash->id]['problem']);
    }

    #[Test]
    public function fertilizer_on_every_area_leaves_nothing_to_compare(): void
    {
        $this->addon();
        foreach (array_keys($this->blocks) as $name) {
            $this->harvest($name, '2026-06-15', 100);
        }
        $this->give($this->urea, '2026-02-01', array_keys($this->blocks));
        $urea = app(FertilizerEffect::class)->compare($this->farm, [])['results'][0];
        $this->assertSame('all_given', $urea['problem']);
        $this->assertSame(6, $urea['with_n']);
        $this->assertEqualsWithDelta(1.0, $urea['seasons'][0]['areas'][0]['amount'], 0.001); // 10 kg over 10 trees
    }

    #[Test]
    public function two_fertilizers_always_given_together_are_flagged(): void
    {
        $this->addon();
        $this->twoSeasons();
        $this->give($this->potash, '2025-02-01', ['A', 'B', 'C']);
        $this->give($this->potash, '2026-02-01', ['A', 'B', 'C']);
        $this->assertSame('بوتاس', app(FertilizerEffect::class)->compare($this->farm, ['items' => [$this->urea->id]])['results'][0]['mixed_with']);
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_basic_package_limits_are_enforced(string $locale): void
    {
        $this->addon();
        $this->twoSeasons();
        $this->harvest('A', '2024-06-15', 100);
        $more = array_map(fn (int $i) => $this->fertilizer("سماد {$i}", 100, 100), range(1, 3));
        foreach ($more as $item) {
            $this->give($item, '2026-02-02', ['D']);
        }
        app()->setLocale($locale);
        $four = http_build_query(['items' => [$this->urea->id, ...array_map(fn ($i) => $i->id, $more)]]);

        $this->visit($this->owner, "fertilizer?{$four}", $locale)->assertOk()->assertInertia(fn ($page) => $page->component('Analytics/Fertilizer')
            ->where('problems.0', trans('web.analytics.limit.products', ['count' => 3], $locale))
            ->where('data.options.periods.2.allowed', false)->where('data.options.periods.1.allowed', true)
            ->has('data.comparison.items', 3)->has('data.comparison.periods', 2));
        $this->visit($this->owner, 'fertilizer?periods[]=year:2024', $locale)->assertInertia(fn ($page) => $page->where('problems.0', trans('web.analytics.limit.seasons', ['count' => 2], $locale)));
        $this->visit($this->owner, 'fertilizer?level=tree', $locale)->assertInertia(fn ($page) => $page->where('problems.0', trans('web.analytics.limit.level', [], $locale)));
        $this->visit($this->owner, 'fertilizer?metric=growth', $locale)->assertInertia(fn ($page) => $page->where('problems.0', trans('web.analytics.limit.addon', [], $locale)));
        // The file is held to the same limits.
        $this->visit($this->owner, "fertilizer/export?format=xlsx&{$four}", $locale)->assertRedirect()->assertSessionHasErrors('items');

        $this->addon('advanced_analytics');
        $this->visit($this->owner, "fertilizer?{$four}", $locale)->assertInertia(fn ($page) => $page->has('problems', 0)->has('data.comparison.items', 4)->has('data.comparison.periods', 3));
    }

    #[Test]
    public function trees_are_compared_where_harvests_name_them(): void
    {
        $this->addon('advanced_analytics');
        $this->give($this->urea, '2026-02-01', ['A']);
        foreach (['A' => 20, 'B' => 10] as $name => $kg) {
            $trees = Plant::query()->where('land_unit_id', $this->blocks[$name]->id)->orderBy('position_no')->pluck('id')->all();
            $this->harvest($name, '2026-06-01', $kg * 4, array_slice($trees, 0, 4));
            $this->harvest($name, '2026-06-10', $kg, array_slice($trees, 0, 1));
        }
        $r = app(FertilizerEffect::class)->compare($this->farm, ['items' => [$this->urea->id], 'level' => 'tree']);
        $areas = collect($r['results'][0]['seasons'][0]['areas'])->keyBy('name');
        $this->assertEqualsCanonicalizing([40.0, 20.0, 20.0, 20.0], $areas['A']['trees']);
        $this->assertEqualsWithDelta(25.0 - 12.5, $r['results'][0]['difference'], 0.001);
        $this->assertSame('few', $r['results'][0]['confidence']);
    }

    #[Test]
    public function costs_reach_the_kg_they_were_spent_on(): void
    {
        $this->addon('advanced_analytics');
        $this->twoSeasons();
        $cost = fn (array $data) => FarmCost::query()->create(['farm_id' => $this->farm->id, 'currency' => 'YER', 'category' => 'labour', ...$data]);
        $cost(['amount' => 6000, 'spent_on' => '2026-03-01']);                                                               // 1000 a block
        $cost(['amount' => 500, 'spent_on' => '2026-03-01', 'land_unit_id' => $this->blocks['D']->id, 'category' => 'water']);
        $cost(['amount' => 7310, 'spent_on' => '2025-12-31', 'covers_until' => '2026-12-30', 'category' => 'rent']);            // one day of 365 in 2025
        $lot = Harvest::query()->where('land_unit_id', $this->blocks['D']->id)->where('harvested_on', '2026-06-15')->firstOrFail()->lots()->firstOrFail();
        app(HarvestLots::class)->takeOut($lot, ['type' => 'sale', 'quantity' => 100, 'unit' => 'kg', 'total_price' => 30000, 'occurred_at' => '2027-01-05']);
        app(HarvestLots::class)->takeOut($lot, ['type' => 'sale', 'quantity' => 10, 'unit' => 'kg', 'occurred_at' => '2026-07-01']);

        $data = app(CostAnalysis::class)->for($this->farm, 'year:2026');
        $rows = collect($data['rows'])->keyBy('name');
        $rent = 7310 * 364 / 365 / 6;
        // A: labour, rent and 10 kg of urea at 200.
        $this->assertEqualsWithDelta(1000 + $rent + 2000, $rows['A']['cost'], 0.02);
        $this->assertEqualsWithDelta((1000 + $rent + 500) / 110, $rows['D']['cost_per_kg'], 0.01);
        // A lot sold after New Year still belongs to its harvest.
        $this->assertEqualsWithDelta(30000 - (1000 + $rent + 500), $rows['D']['profit'], 0.02);
        $this->assertEqualsWithDelta(10, $data['totals']['unpriced_kg'], 0.001);
        $this->assertEqualsWithDelta(300, $data['totals']['price_per_kg'], 0.001);
        $this->assertSame(0.0, $data['unplaced']);
        $this->assertSame([__('enums.cost_category.fuel')], $data['uncounted']);
        $this->assertSame([], $data['without_price']);
        $all = array_sum(array_column($data['trend'], 'cost'));
        $this->assertEqualsWithDelta(6000 + 500 + 7310 + 2 * 6000, $all, 0.05); // nothing lost or counted twice

        $this->give($this->potash, '2026-02-01', ['A']);
        $this->facts();
        $this->assertSame(['بوتاس'], app(CostAnalysis::class)->for($this->farm)['without_price']);
    }

    #[Test]
    public function harvests_recorded_at_two_levels_are_put_together(): void
    {
        $this->addon('advanced_analytics');
        $field = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'field', 'name' => 'الحقل']);
        DB::table('land_units')->whereIn('id', [$this->blocks['A']->id, $this->blocks['B']->id])->update(['parent_id' => $field->id]);
        $this->harvest('A', '2026-06-01', 100);
        $this->harvest('B', '2026-06-01', 50);
        $this->blocks['X'] = $field;
        $this->harvest('X', '2026-06-20', 40); // the whole field: shared by size
        $facts = $this->facts()->for($this->farm)->where('harvests', '>', 0)->keyBy('plot');
        $this->assertSame(['A', 'B'], $facts->keys()->sort()->values()->all());
        $this->assertEqualsWithDelta(120, $facts['A']->kg, 0.001);
        $this->assertEqualsWithDelta(70, $facts['B']->kg, 0.001);

        // Once most is recorded for the field, the field is what gets analysed.
        $this->harvest('X', '2026-07-20', 400);
        $facts = $this->facts()->for($this->farm)->where('harvests', '>', 0);
        $this->assertSame(['الحقل'], $facts->pluck('plot')->all());
        $this->assertEqualsWithDelta(590, $facts->first()->kg, 0.001);
        $this->assertSame(20, $facts->first()->plants);
    }

    #[Test]
    public function yield_is_set_against_the_average_and_forecast_from_the_past(): void
    {
        $this->addon('advanced_analytics', 'fruit_tracking');
        $this->travelTo('2026-03-01');
        foreach (['2023' => 100, '2024' => 200, '2025' => 100] as $year => $kg) {
            $this->harvest('A', "{$year}-06-15", $kg);
            $this->harvest('B', "{$year}-06-15", $kg * 3);
        }
        $data = app(YieldAnalysis::class)->for($this->farm);
        $this->assertSame('year:2025', $data['period_id']);
        $this->assertEqualsWithDelta(20.0, $data['mean'], 0.001);
        $this->assertSame([50.0, -50.0], array_column($data['rows'], 'difference'));
        $this->assertCount(2, $data['shapes']);
        $forecast = collect($data['forecast']['rows'])->keyBy('name');
        // 100, 200 and 100 kg weighted 1, 0.6 and 0.36.
        $this->assertEqualsWithDelta((100 + 120 + 36) / 1.96, $forecast['A']['kg'], 0.1);
        // 2025 guessed from 2024 and 2023: (200 + 60) / 1.6 = 162.5, 62.5 % off; 2024 from 2023: 100, 50 % off.
        $this->assertEqualsWithDelta(56, $data['forecast']['error'], 0.5);
        $this->assertSame(4, $data['forecast']['tested']);

        // A fruit count with measured fruit is better than the past.
        $tree = Plant::query()->where('land_unit_id', $this->blocks['A']->id)->firstOrFail();
        $base = ['organization_id' => $this->organization->id];
        DB::table('fruits')->insert([...$base, 'id' => $fruit = (string) Str::uuid7(), 'farm_id' => $this->farm->id, 'plant_id' => $tree->id, 'tag_code' => 'T1', 'status' => 'growing']);
        DB::table('fruit_measurements')->insert([...$base, 'id' => (string) Str::uuid7(), 'fruit_id' => $fruit, 'measured_on' => '2026-02-20', 'weight_g' => 250]);
        DB::table('fruit_counts')->insert([...$base, 'id' => (string) Str::uuid7(), 'farm_id' => $this->farm->id, 'land_unit_id' => $this->blocks['A']->id, 'crop_id' => $this->crop('mango'),
            'stage' => 'young', 'method' => 'sampled', 'counted_on' => '2026-02-25', 'count' => 100, 'sample_size' => 1, 'plants_total' => 10, 'estimated_total' => 1000]);
        $this->facts();
        $a = collect(app(YieldAnalysis::class)->for($this->farm)['forecast']['rows'])->firstWhere('name', 'A');
        $this->assertSame(['fruit', 250.0], [$a['basis'], $a['kg']]);
    }

    #[Test]
    public function water_and_weather_stand_next_to_the_yield(): void
    {
        $this->addon('advanced_analytics');
        $this->travelTo('2026-03-01');
        $location = (string) Str::uuid7();
        DB::table('weather_locations')->insert(['id' => $location, 'latitude' => 15.35, 'longitude' => 44.2, 'created_at' => now(), 'updated_at' => now()]);
        $this->farm->forceFill(['weather_location_id' => $location])->save();
        foreach (range(2021, 2025) as $i => $year) {
            $this->harvest('A', "{$year}-06-15", 100 + $i * 10);
            DB::table('weather_days')->insert(['weather_location_id' => $location, 'date' => "{$year}-03-01", 'source' => 'power', 'tmin_c' => 10, 'tmax_c' => 30, 'precip_mm' => 20 + $i * 5]);
            DB::table('weather_days')->insert(['weather_location_id' => $location, 'date' => "{$year}-09-01", 'source' => 'power', 'tmin_c' => 10, 'tmax_c' => 30, 'precip_mm' => 500]); // after the harvest
        }
        app(WateringRecorder::class)->record($this->farm, ['land_unit_id' => $this->blocks['A']->id, 'watered_on' => '2025-04-01', 'method' => 'drip', 'litres' => 70000]);
        app(WateringRecorder::class)->record($this->farm, ['land_unit_id' => $this->blocks['A']->id, 'watered_on' => '2024-04-01', 'method' => 'drip', 'litres' => null, 'hours' => 2]);
        $data = app(GrowingConditions::class)->for($this->farm->fresh());
        $this->assertSame(5, $data['measured_seasons']);
        $this->assertEqualsWithDelta(40.0, $data['seasons'][4]['weather']['rain'], 0.001);
        $rain = collect($data['weather_links'])->firstWhere('key', 'rain');
        $this->assertEqualsWithDelta(1.0, $rain['r'], 0.001);
        $water = collect($data['water'])->keyBy('period');
        $this->assertEqualsWithDelta(2.0, $water['2025']['kg_per_m3'], 0.001); // 140 kg from 70 m³
        $this->assertEqualsWithDelta(7.0, $water['2025']['mm'], 0.001);
        $this->assertNull($water['2024']['kg_per_m3']);
        $this->assertSame(1, $water['2024']['unmeasured']);
    }

    /** @param array<string, array{0: float, 1: string|null}> $numbers measurement => value, method */
    private function sample(string $kind, ?LandUnit $unit, string $on, array $numbers, array $more = []): LabTest
    {
        $test = LabTest::query()->create(['farm_id' => $this->farm->id, 'kind' => $kind, 'land_unit_id' => $unit?->id, 'sampled_on' => $on, ...$more]);
        foreach ($numbers as $measurement => [$value, $method]) {
            $test->results()->create(['measurement' => $measurement, 'method' => $method, 'value' => $value]);
        }

        return $test;
    }

    #[Test]
    public function each_harvest_gets_the_sample_that_speaks_for_it(): void
    {
        $field = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'field', 'name' => 'حقل']);
        foreach (['B', 'C'] as $name) {
            $this->blocks[$name]->update(['parent_id' => $field->id]);
        }
        $row = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'row', 'name' => 'صف', 'parent_id' => $this->blocks['D']->id]);
        $other = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'row', 'name' => 'صف 2', 'parent_id' => $this->blocks['D']->id]);
        foreach (array_keys($this->blocks) as $name) {
            $this->harvest($name, '2026-06-15', 100);
        }
        $this->sample('soil', $this->blocks['A'], '2025-06-10', ['ph' => [5, null]]); // more than a year before
        $this->sample('soil', $this->blocks['A'], '2025-09-01', ['ph' => [6, null]]);
        $this->sample('soil', $this->blocks['A'], '2026-02-01', ['ph' => [7, null]]);
        $this->sample('soil', $this->blocks['A'], '2026-03-01', ['ph' => [9, 'one_to_one']]); // a method used once
        $this->sample('soil', $this->blocks['A'], '2026-04-01', ['ph' => [9.5, null]], ['depth_from_cm' => 30, 'depth_to_cm' => 60]);
        $this->sample('soil', $this->blocks['A'], '2026-07-01', ['ph' => [4, null]]); // after the harvest
        $this->sample('soil', $field, '2026-02-01', ['ph' => [7.5, null]]);
        $this->sample('soil', $row, '2026-02-01', ['ph' => [6, null]]);
        $this->sample('soil', $other, '2026-02-01', ['ph' => [8, null]]);
        $this->sample('soil', null, '2026-01-01', ['ph' => [6.6, null]]);
        $this->sample('leaf', $this->blocks['A'], '2026-04-01', ['nitrogen' => [1.4, null]], ['crop_id' => $this->crop('mango')]);
        $this->sample('leaf', $this->blocks['B'], '2026-04-01', ['nitrogen' => [2.4, null]], ['crop_id' => $this->crop('banana')]);

        $facts = $this->facts()->for($this->farm)->keyBy('plot');
        $ph = $facts->map(fn ($f) => $f->tests['soil.ph']['value'] ?? null)->all();
        $this->assertEquals(['A' => 7.0, 'B' => 7.5, 'C' => 7.5, 'D' => 7.0, 'E' => 6.6, 'F' => 6.6], $ph);
        $this->assertSame($facts['B']->tests['soil.ph']['test'], $facts['C']->tests['soil.ph']['test']);
        $this->assertEqualsWithDelta(1.4, $facts['A']->tests['leaf.nitrogen']['value'], 0.0001);
        $this->assertArrayNotHasKey('leaf.nitrogen', $facts['B']->tests);

        // B and C share a sample, and so do E and F: four samples, not six.
        $soil = collect(app(SoilAnalysis::class)->for($this->farm)['measurements'])->keyBy('key');
        $this->assertCount(4, $soil['soil.ph']['points']);
        $this->assertSame(__('web.analytics.conditions.few_points'), $soil['soil.ph']['sentence']);
        $this->assertSame([], $soil['leaf.nitrogen']['points']);
        $this->assertSame(__('web.analytics.soil.one_area'), $soil['leaf.nitrogen']['sentence']);
    }

    #[Test]
    public function soil_numbers_are_set_against_the_yield_of_their_season(): void
    {
        MeasurementRange::query()->create(['kind' => 'soil', 'measurement' => 'organic_matter', 'low_below' => 1.5, 'high_above' => 3]);
        // The second season gave twice as much everywhere, which is not the soil's doing.
        foreach (['2025' => 1, '2026' => 2] as $year => $times) {
            foreach (array_keys($this->blocks) as $i => $name) {
                $this->sample('soil', $this->blocks[$name], "{$year}-01-10", ['organic_matter' => [1 + $i * 0.2, null], 'potassium' => [[200, 260, 210, 250, 220, 230][$i], null]]);
                $this->harvest($name, "{$year}-06-15", (75 + $i * 10) * $times);
            }
        }
        $soil = collect(app(SoilAnalysis::class)->for($this->farm)['measurements'])->keyBy('key');
        $organic = $soil['soil.organic_matter'];
        $this->assertCount(12, $organic['points']);
        $this->assertEqualsWithDelta(1.0, $organic['link']['r'], 0.001);
        $this->assertSame(__('web.analytics.conditions.strong_more', ['count' => 12]), $organic['sentence']);
        // 1.0, 1.2 and 1.4 % are low: 75, 85 and 95 % of the season's average.
        $this->assertSame(['label' => __('enums.test_level.low'), 'n' => 6, 'y' => 85.0], $organic['levels']['low']);
        $this->assertSame(['label' => __('enums.test_level.suitable'), 'n' => 6, 'y' => 115.0], $organic['levels']['suitable']);
        $this->assertSame(['label' => __('enums.test_level.high'), 'n' => 0, 'y' => null], $organic['levels']['high']);
        $this->assertNull($soil['soil.potassium']['levels']);
        $this->assertSame(__('web.analytics.conditions.unclear', ['count' => 12]), $soil['soil.potassium']['sentence']);
    }

    #[Test]
    #[DataProvider('locales')]
    public function soil_numbers_need_permission_to_see_tests(string $locale): void
    {
        $this->addon('advanced_analytics');
        $this->twoSeasons();
        foreach (['A', 'B'] as $i => $name) {
            $this->sample('soil', $this->blocks[$name], '2026-01-10', ['ph' => [7 + $i, null]]);
        }
        $this->visit($this->owner, 'soil', $locale)->assertOk()->assertInertia(fn ($page) => $page->has('data.measurements', 1)->has('data.measurements.0.points', 2));
        $report = 'reports?group_by=season&measures[]=kg&measures[]=soil.ph';
        $this->visit($this->owner, $report, $locale)->assertInertia(fn ($page) => $page->has('data.table.columns', 3)->where('data.table.rows.1.2', 7.5)
            ->where('data.measures', fn ($m) => collect($m)->pluck('id')->filter(fn ($id) => str_contains($id, '.'))->values()->all() === ['soil.ph']));

        $membership = Membership::query()->where('organization_id', $this->organization->id)->where('user_id', $this->manager->id)->firstOrFail();
        app(Members::class)->savePermissions($membership, [Permission::LabTestsView->value => ['allowed' => false, 'scope' => PermissionScope::AssignedFarms->value]], $this->owner);
        $this->visit($this->manager, 'soil', $locale)->assertForbidden();
        $this->visit($this->manager, $report, $locale)->assertInertia(fn ($page) => $page->has('data.table.columns', 2)->has('data.table.notes', 1));
    }

    #[Test]
    public function disease_shows_trees_at_risk_and_how_treatments_ended(): void
    {
        $this->addon('advanced_analytics');
        $trees = Plant::query()->where('land_unit_id', $this->blocks['A']->id)->orderBy('position_no')->pluck('id')->all();
        $mildew = DB::table('health_conditions')->whereNull('organization_id')->value('id');
        $number = 0;
        $case = function (string $on, ?string $closed, array $plants, ?string $product = null) use (&$number, $mildew): void {
            $id = (string) Str::uuid7();
            DB::table('health_cases')->insert(['id' => $id, 'organization_id' => $this->organization->id, 'farm_id' => $this->farm->id, 'number' => ++$number, 'target' => 'plants', 'land_unit_id' => $this->blocks['A']->id,
                'crop_id' => $this->crop('mango'), 'source' => 'worker', 'status' => $closed ? 'closed' : 'treating', 'severity' => 'medium', 'priority' => 'normal', 'opened_at' => $on, 'closed_at' => $closed, 'outcome' => $closed ? 'resolved' : null, 'created_at' => $on, 'updated_at' => $on]);
            DB::table('health_case_plants')->insert(array_map(fn (string $p) => ['health_case_id' => $id, 'plant_id' => $p], $plants));
            DB::table('diagnoses')->insert(['id' => (string) Str::uuid7(), 'health_case_id' => $id, 'health_condition_id' => $mildew, 'confidence' => 'high', 'status' => 'confirmed', 'created_at' => $on, 'updated_at' => $on]);
            if ($product !== null) {
                $rx = (string) Str::uuid7();
                DB::table('prescriptions')->insert(['id' => $rx, 'organization_id' => $this->organization->id, 'farm_id' => $this->farm->id, 'health_case_id' => $id, 'status' => 'completed', 'starts_on' => substr($on, 0, 10)]);
                DB::table('prescription_lines')->insert(['id' => (string) Str::uuid7(), 'prescription_id' => $rx, 'name' => $product]);
                DB::table('prescription_applications')->insert(['id' => (string) Str::uuid7(), 'prescription_id' => $rx, 'sequence' => 1, 'due_on' => substr($on, 0, 10), 'status' => 'done', 'applied_at' => $on]);
            }
        };
        $case('2026-08-01 08:00', '2026-08-11 08:00', [$trees[0]], 'كبريت');
        $case('2026-08-05 08:00', '2026-08-25 08:00', [$trees[9]], 'كبريت');
        $case('2026-11-20 08:00', null, [$trees[0]]); // the first tree again, still open

        $today = CarbonImmutable::parse('2026-12-10');
        $data = app(DiseaseAnalysis::class)->for($this->farm, [$mildew], $today->subDays(181), $today, 10, true);
        // Trees stand 5 m apart: the second and third are within 10 m of the first (allowing for rounding of the ground distance).
        $this->assertSame([5.0, 10.0], array_map(fn (array $r) => round($r['metres']), $data['map']['risk']));
        $this->assertSame([['name' => 'A', 'trees' => 2, 'nearest' => 5.0]], $data['map']['risk_areas']);
        $this->assertCount(3, $data['map']['sick']);
        $this->assertCount(1, $data['treatments']);
        $t = $data['treatments'][0];
        $this->assertSame(['كبريت', 2, 2, 1, 2], [$t['treatment'], $t['closed'], $t['recovered'], $t['came_back'], $t['recent']]);
        $this->assertEqualsWithDelta(15.0, $t['days'], 0.001);
        $this->assertSame(3, array_sum($data['spread']['series'][0]['cases']));

        // On the basic package only the weekly numbers show.
        $basic = app(DiseaseAnalysis::class)->for($this->farm, [$mildew], $today->subDays(181), $today, 10, false);
        $this->assertNull($basic['map']);
        $this->assertNull($basic['treatments']);
    }

    #[Test]
    #[DataProvider('locales')]
    public function costs_and_profit_are_for_the_owner_and_farm_managers(string $locale): void
    {
        $this->addon('advanced_analytics');
        $this->twoSeasons();
        $tabs = fn (TestResponse $r) => array_column($r->inertiaProps('tabs'), 'key');
        foreach ([$this->owner, $this->manager] as $user) {
            $page = $this->visit($user, 'costs', $locale)->assertOk();
            $this->assertContains('costs', $tabs($page));
        }
        $page = $this->visit($this->viewer, 'yield', $locale)->assertOk();
        $this->assertNotContains('costs', $tabs($page));
        $this->visit($this->viewer, 'costs', $locale)->assertForbidden();

        $query = 'group_by=season&measures[]=kg&measures[]=profit';
        $table = $this->visit($this->viewer, "reports?{$query}", $locale)->assertOk()->inertiaProps('data.table');
        $this->assertCount(2, $table['columns']);
        $this->assertStringContainsString(trans('web.analytics.measures.profit', [], $locale), $table['notes'][0]);
        $this->assertCount(3, $this->visit($this->manager, "reports?{$query}", $locale)->inertiaProps('data.table.columns'));

        // The owner can give it to someone else.
        $membership = Membership::query()->where('organization_id', $this->organization->id)->where('user_id', $this->viewer->id)->firstOrFail();
        app(Members::class)->savePermissions($membership, [Permission::CostsView->value => ['allowed' => true, 'scope' => PermissionScope::AssignedFarms->value]], $this->owner);
        $this->visit($this->viewer, 'costs', $locale)->assertOk();
    }

    #[Test]
    #[DataProvider('locales')]
    public function every_page_and_file_works_in_both_languages(string $locale): void
    {
        $this->addon('advanced_analytics');
        $this->twoSeasons();
        foreach (['fertilizer', 'costs', 'yield', 'conditions', 'soil', 'disease', 'compare', 'reports'] as $tab) {
            $this->visit($this->owner, $tab, $locale)->assertOk()->assertInertia(fn ($page) => $page->component('Analytics/'.ucfirst($tab))->where('included', true)->has('problems', 0));
            $query = $tab === 'reports' ? '&group_by=season_area&measures[]=kg&measures[]=cost_kg' : '';
            foreach (['pdf' => '%PDF', 'xlsx' => 'PK'] as $format => $start) {
                $file = $this->visit($this->owner, "{$tab}/export?format={$format}{$query}", $locale)->assertOk()->assertDownload();
                $this->assertStringStartsWith($start, $file->getContent(), "{$tab} {$format}");
            }
        }
        $sheet = $this->sheet($this->visit($this->owner, 'reports/export?format=xlsx&raw=1', $locale)->getContent());
        $this->assertSame(trans('web.analytics.measures.kg', [], $locale), $sheet[0][3]);
        $this->assertCount(13, $sheet); // a heading, then 6 areas in 2 seasons
        $this->assertStringNotContainsString('web.analytics', json_encode($sheet));
    }

    /** A new trial farm: advanced analytics, but nothing drawn or recorded yet. */
    #[Test]
    #[DataProvider('locales')]
    public function every_page_opens_for_a_farm_with_nothing_in_it(string $locale): void
    {
        $this->farm = $this->farmFor($this->organization);
        $this->addon('advanced_analytics');
        foreach (['fertilizer', 'costs', 'yield', 'conditions', 'soil', 'disease', 'compare', 'reports'] as $tab) {
            $this->visit($this->owner, $tab, $locale)->assertOk()->assertInertia(fn ($page) => $page->where('included', true));
        }
    }

    #[Test]
    public function a_platform_admin_outside_the_organization_gets_no_link_to_its_billing(): void
    {
        $this->assertNotNull($this->visit($this->owner, 'yield')->inertiaProps('urls.upgrade'));
        $this->assertNull($this->visit(User::factory()->platformAdmin()->create(), 'yield')->inertiaProps('urls.upgrade'));
    }

    #[Test]
    public function names_never_become_formulas_in_excel(): void
    {
        $this->addon('advanced_analytics');
        $this->blocks['A']->update(['name' => '=1+1']);
        $this->harvest('A', '2026-06-15', 100);
        $sheet = $this->sheet($this->visit($this->owner, 'yield/export?format=xlsx')->getContent());
        $this->assertSame('=1+1', $sheet[1][0]);
        $this->assertEquals(100, $sheet[1][1]);
    }

    /** @return list<list<mixed>> */
    private function sheet(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'sheet');
        file_put_contents($path, $content);
        $reader = new Reader;
        $reader->open($path);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();
        unlink($path);

        return $rows;
    }

    #[Test]
    #[DataProvider('locales')]
    public function without_the_add_on_the_other_pages_say_what_they_offer(string $locale): void
    {
        $this->addon();
        $this->twoSeasons();
        $this->visit($this->owner, 'yield', $locale)->assertOk()->assertInertia(fn ($page) => $page->where('included', false)->where('data', null)->where('urls.upgrade', fn ($url) => $url !== null));
        $this->visit($this->manager, 'yield', $locale)->assertInertia(fn ($page) => $page->where('urls.upgrade', null));
        $this->visit($this->owner, 'yield/export?format=pdf', $locale)->assertForbidden();
        tenancy()->end();
        $this->actingAs($this->owner)->post($this->url('reports'), ['name' => 'x', 'group_by' => 'season', 'measures' => ['kg']])->assertForbidden();
    }

    #[Test]
    #[DataProvider('locales')]
    public function saved_reports_are_emailed_with_each_persons_own_figures(string $locale): void
    {
        Notification::fake();
        $this->addon('advanced_analytics');
        $this->twoSeasons();
        $body = ['name' => 'تقرير الأسبوع', 'group_by' => 'season', 'measures' => ['kg', 'profit'], 'schedule' => 'weekly', 'recipients' => [$this->owner->id, $this->viewer->id]];
        $outsider = User::factory()->create();
        tenancy()->end();
        $this->actingAs($this->owner);
        $this->post($this->url('reports'), [...$body, 'recipients' => [$outsider->id]])->assertSessionHasErrors('recipients.0');
        $this->post($this->url('reports'), [...$body, 'recipients' => []])->assertSessionHasErrors('recipients');
        $this->post($this->url('reports'), $body)->assertSessionHasNoErrors()->assertRedirect();
        $report = AnalyticsReport::query()->withoutGlobalScopes()->firstOrFail();

        $this->artisan('analytics:send-reports')->assertSuccessful();
        Notification::assertNothingSent(); // Thursday
        $this->travelTo('2026-12-13 06:00:00'); // Sunday
        $this->artisan('analytics:send-reports');
        $this->artisan('analytics:send-reports');
        Notification::assertSentTimes(ReportReady::class, 2);

        $this->viewer->forceFill(['locale' => $locale])->save();
        $mail = (new ReportReady($report->id))->toMail($this->viewer->fresh());
        $this->assertStringContainsString(trans('notifications.report_ready.open', [], $locale), $mail->actionText);
        $this->assertStringStartsWith('%PDF', $mail->rawAttachments[0]['data']);
        $this->assertStringContainsString($this->farm->name, $mail->subject);

        // Someone else can read the report but not change it; its maker can.
        $this->actingAs($this->viewer)->delete($this->url("reports/{$report->id}"))->assertForbidden();
        $this->actingAs($this->manager)->put($this->url("reports/{$report->id}"), [...$body, 'schedule' => ''])->assertSessionHasNoErrors();
        $this->assertNull($report->fresh()->schedule);
        $this->actingAs($this->owner)->delete($this->url("reports/{$report->id}"))->assertRedirect();
        $this->assertDatabaseCount('analytics_reports', 0);
    }

    #[Test]
    public function farms_are_compared_only_where_the_person_and_the_plan_allow(): void
    {
        $this->addon('advanced_analytics');
        $this->twoSeasons();
        $other = $this->farmFor($this->organization, ['name' => 'المزرعة الثانية']);
        $third = $this->farmFor($this->organization, ['name' => 'المزرعة الثالثة']);
        $this->subscribe($other, 'basic', ['advanced_analytics']);
        $this->subscribe($third);
        $unit = $this->block('ب', 44.3, $other);
        $store = Warehouse::query()->create(['name' => 'مخزن', 'farm_id' => $other->id]);
        app(HarvestRecorder::class)->record($other, ['harvested_on' => '2026-06-01', 'land_unit_id' => $unit->id, 'crop_id' => $this->crop('mango'), 'lots' => [['quantity' => 500, 'unit' => 'kg', 'warehouse_id' => $store->id]]]);

        $data = $this->visit($this->owner, 'compare')->assertOk()->inertiaProps('data');
        $this->assertSame('2026', $data['year']);
        $farms = collect($data['farms'])->keyBy('name');
        $this->assertEquals(50, $farms['المزرعة الثانية']['kg_tree']);
        $this->assertEquals(13, $farms[$this->farm->name]['kg_tree']); // 780 kg from 60 trees
        $this->assertSame(['المزرعة الثالثة'], $data['without_addon']);
        // This member works on one farm only.
        $this->assertCount(1, $this->visit($this->viewer, 'compare')->inertiaProps('data.farms'));
    }

    #[Test]
    #[DataProvider('locales')]
    public function costs_are_recorded_in_the_panel(string $locale): void
    {
        $this->subscribe($this->farm);
        app()->setLocale($locale);
        $this->manager->forceFill(['locale' => $locale])->save();
        $this->actingAs($this->manager->fresh());
        filament()->setCurrentPanel('org');
        filament()->setTenant($this->organization);
        Livewire::test(FarmCostResource\Pages\CreateFarmCost::class)
            ->fillForm(['farm_id' => $this->farm->id, 'category' => 'labour', 'amount' => 2500, 'land_unit_id' => $this->blocks['A']->id, 'spent_on' => '2026-05-01', 'covers_until' => '2026-04-01'])
            ->call('create')->assertHasFormErrors(['covers_until'])
            ->fillForm(['covers_until' => null])->call('create')->assertHasNoFormErrors();
        $cost = FarmCost::query()->firstOrFail();
        $this->assertSame(['2500.00', 'YER', $this->manager->id], [$cost->amount, $cost->currency, $cost->created_by]);
        Livewire::test(FarmCostResource\Pages\CreateFarmCost::class)
            ->fillForm(['farm_id' => $this->farm->id, 'category' => 'fertilizer', 'amount' => 1, 'spent_on' => '2026-05-01'])
            ->call('create')->assertHasFormErrors(['category']);
        Livewire::test(FarmCostResource\Pages\ListFarmCosts::class)->assertCanSeeTableRecords([$cost])->assertSee(__('enums.cost_category.labour'))->assertDontSee('fields.');

        $this->actingAs($this->viewer);
        $this->assertFalse(FarmCostResource::canViewAny());
    }
}

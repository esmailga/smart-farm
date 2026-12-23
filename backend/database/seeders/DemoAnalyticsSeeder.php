<?php

namespace Database\Seeders;

use App\Domains\Access\Enums\Role;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Billing\Enums\SubscriptionStatus;
use App\Domains\Billing\Models\Addon;
use App\Domains\Billing\Models\Package;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Farms\Enums\LandUnitType;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Season;
use App\Domains\Farms\Services\GeoJson;
use App\Domains\Fertilization\Services\FertilizerRecorder;
use App\Domains\Harvest\Services\HarvestLots;
use App\Domains\Health\Enums\CaseSource;
use App\Domains\Inventory\Enums\MovementType;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\HarvestRecorder;
use App\Domains\Inventory\Services\InventoryLedger;
use App\Domains\Irrigation\Services\WateringRecorder;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Made-up records for trying the analytics on a developer's computer: two farms of the demo
 * organization with five seasons of harvests, fertilizer, water, weather, costs, sales and
 * disease. Never run by itself: php artisan db:seed --class=DemoAnalyticsSeeder
 *
 * The compound fertilizer really adds about 15 % and the potash nothing, so the comparison
 * can be checked against what was put in.
 */
class DemoAnalyticsSeeder extends Seeder
{
    private Organization $organization;

    private string $crop;

    public function run(): void
    {
        abort_if(app()->environment('production'), 403);
        $this->organization = Organization::query()->where('slug', 'demo-farm')->firstOrFail();
        if (Farm::query()->withoutGlobalScopes()->where('organization_id', $this->organization->id)->where('code', 'DEMO-A1')->exists()) {
            return;
        }
        mt_srand(7);
        $this->crop = Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', 'mango')->value('id');
        $this->organization->run(function (): void {
            $year = now()->year;
            foreach (range($year - 4, $year) as $y) {
                Season::query()->create(['name' => "موسم {$y}", 'starts_on' => "{$y}-01-01", 'ends_on' => "{$y}-12-31"]);
            }
            $this->farm('مزرعة الوادي', 'DEMO-A1', 8, 44.05, 15.20, 1.0, $year);
            $this->farm('مزرعة السهل', 'DEMO-A2', 4, 44.10, 15.10, 0.8, $year);
        });
    }

    private function farm(string $name, string $code, int $blocks, float $lon, float $lat, float $level, int $year): void
    {
        $farm = Farm::query()->create(['name' => $name, 'code' => $code, 'timezone' => 'Asia/Aden', 'area_m2' => $blocks * 7500]);
        $this->subscribe($farm);
        $farm->forceFill(['weather_location_id' => $this->weather($lat, $lon, $year)])->save();
        $areas = [];
        for ($i = 0; $i < $blocks; $i++) {
            $areas[] = $this->block($farm, 'قطعة '.($i + 1), $lon + ($i % 4) * 0.0009, $lat - intdiv($i, 4) * 0.0011);
        }
        $store = Warehouse::query()->create(['name' => 'مخزن '.$name, 'farm_id' => $farm->id]);
        $ledger = app(InventoryLedger::class);
        $buy = function (string $item, float $kg, ?float $cost) use ($store, $ledger, $year): InventoryItem {
            $item = InventoryItem::query()->firstOrCreate(['name' => $item, 'type' => 'fertilizer'], ['dimension' => 'mass', 'default_unit' => 'kg']);
            $ledger->record($store, $item, MovementType::Purchase, ['quantity' => $kg, 'unit' => 'kg', 'total_cost' => $cost, 'occurred_at' => ($year - 5).'-12-01']);

            return $item;
        };
        $compound = $buy('سماد مركب 20-20-20', 20000, 20000 * 900);
        $potash = $buy('سلفات البوتاسيوم', 20000, 20000 * 1100);
        $compost = $buy('سماد عضوي', 50000, null);

        $soil = array_map(fn () => 1 + mt_rand(-12, 12) / 100, $areas);
        $growth = [];
        $season = [0.85, 1.05, 0.92, 1.12, 1.0];
        foreach (range($year - 4, $year) as $n => $y) {
            foreach ($areas as $i => $area) {
                $gets = $i % 2 === 0;
                $dose = $gets ? 40 + ($i / 2 + $n) % 4 * 20 : 0; // kg for the area
                foreach (array_filter([[$compound, $dose], [$potash, ($i + $n) % 3 === 0 ? 50 : 0], [$compost, $i % 4 < 2 ? 500 : 0]], fn (array $f) => $f[1] > 0) as [$item, $kg]) {
                    app(FertilizerRecorder::class)->record($farm, ['item_id' => $item->id, 'method' => 'soil', 'warehouse_id' => $store->id, 'applied_on' => "{$y}-02-10",
                        'areas' => [['land_unit_id' => $area->id, 'quantity' => $kg, 'unit' => 'kg']]]);
                }
                foreach (range(1, 6) as $month) {
                    app(WateringRecorder::class)->record($farm, ['land_unit_id' => $area->id, 'watered_on' => sprintf('%d-%02d-05', $y, $month), 'method' => 'drip', 'litres' => 160000 + mt_rand(0, 40000)]);
                }
                $kg = 48 * 62 * $level * $season[$n] * ($growth[$y][$i] = $soil[$i] * (1 + $dose * 0.0022)) * (1 + mt_rand(-5, 5) / 100);
                $harvest = null;
                foreach (['05-25' => 0.6, '06-20' => 0.4] as $day => $part) {
                    $harvest = app(HarvestRecorder::class)->record($farm, ['harvested_on' => "{$y}-{$day}", 'land_unit_id' => $area->id, 'crop_id' => $this->crop,
                        'lots' => [['quantity' => round($kg * $part), 'unit' => 'kg', 'warehouse_id' => $store->id]]]);
                    app(HarvestLots::class)->takeOut($harvest->lots->first(), ['type' => 'sale', 'quantity' => round($kg * $part * 0.95), 'unit' => 'kg', 'occurred_at' => "{$y}-{$day}",
                        'total_price' => round($kg * $part * 0.95 * (650 + $n * 40)), 'counterparty' => 'سوق علي محسن']);
                }
            }
            foreach (['labour' => 220000, 'fuel' => 130000, 'water' => 60000] as $category => $amount) {
                foreach (range(1, 6) as $month) {
                    $this->cost($farm, $category, $amount * $blocks / 8, sprintf('%d-%02d-28', $y, $month));
                }
            }
            $this->cost($farm, 'rent', 900000 * $blocks / 8, "{$y}-01-01", "{$y}-12-31");
            $this->imagery($farm, $areas, $soil, $y, $n);
        }
        $this->tests($farm, $areas, $soil, $growth);
        $this->disease($farm, $areas[1]);
        $this->fruit($farm, $areas[0], $year);
    }

    private function subscribe(Farm $farm): void
    {
        $subscription = Subscription::query()->create([
            'farm_id' => $farm->id, 'package_id' => Package::query()->where('code', 'basic')->value('id'),
            'status' => SubscriptionStatus::Active, 'starts_at' => now()->startOfDay(), 'ends_at' => now()->addYear(),
        ]);
        foreach (Addon::query()->pluck('id') as $addon) {
            $subscription->addons()->attach($addon, ['id' => (string) Str::uuid7()]);
        }
        $doctor = User::query()->where('email', 'doctor@example.test')->first();
        if ($doctor !== null) {
            app(AccessManager::class)->assignRole($doctor, $this->organization, Role::AgriDoctor);
            $farm->users()->syncWithoutDetaching([$doctor->id => ['id' => (string) Str::uuid7()]]);
        }
    }

    /** About 0.75 ha with 48 trees in rows of 8. */
    private function block(Farm $farm, string $name, float $lon, float $lat): LandUnit
    {
        [$w, $h] = [0.0008, 0.00095];
        $unit = LandUnit::query()->create(['farm_id' => $farm->id, 'type' => LandUnitType::Block, 'name' => $name, 'geometry' => app(GeoJson::class)->toGeometry(
            ['type' => 'Polygon', 'coordinates' => [[[$lon, $lat], [$lon + $w, $lat], [$lon + $w, $lat + $h], [$lon, $lat + $h], [$lon, $lat]]]], ['Polygon'])]);
        $rows = [];
        for ($i = 0; $i < 48; $i++) {
            $x = $lon + $w * (($i % 8) + 0.5) / 8;
            $y = $lat + $h * (intdiv($i, 8) + 0.5) / 6;
            $rows[] = ['id' => (string) Str::uuid7(), 'organization_id' => $farm->organization_id, 'farm_id' => $farm->id, 'land_unit_id' => $unit->id, 'crop_id' => $this->crop,
                'tag_code' => 'M'.strtoupper(Str::random(8)), 'row_no' => intdiv($i, 8) + 1, 'position_no' => $i % 8 + 1, 'planted_at' => '2012-03-01',
                'location' => DB::raw("ST_SetSRID(ST_MakePoint({$x}, {$y}), 4326)"), 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('plants')->insert($rows);

        return $unit->fresh();
    }

    private function cost(Farm $farm, string $category, float $amount, string $on, ?string $until = null): void
    {
        DB::table('farm_costs')->insert(['id' => (string) Str::uuid7(), 'organization_id' => $farm->organization_id, 'farm_id' => $farm->id, 'category' => $category, 'amount' => $amount,
            'currency' => 'YER', 'spent_on' => $on, 'covers_until' => $until, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function weather(float $lat, float $lon, int $year): string
    {
        $id = (string) Str::uuid7();
        DB::table('weather_locations')->insert(['id' => $id, 'latitude' => $lat, 'longitude' => $lon, 'created_at' => now(), 'updated_at' => now()]);
        $days = [];
        for ($day = CarbonImmutable::parse(($year - 4).'-01-01'); $day->isPast(); $day = $day->addDay()) {
            $warm = sin(($day->dayOfYear - 100) / 365 * 2 * M_PI) * 6 + ($day->year % 3 - 1);
            $wet = in_array($day->month, [3, 4, 7, 8], true) && mt_rand(0, 9) < 2 + $day->year % 4;
            $days[] = ['weather_location_id' => $id, 'date' => $day->toDateString(), 'source' => 'power', 'tmin_c' => round(11 + $warm + mt_rand(-20, 20) / 10, 1), 'tmax_c' => round(26 + $warm + mt_rand(-20, 20) / 10, 1),
                'precip_mm' => $wet ? mt_rand(2, 18) : 0, 'et0_mm' => round(4.5 + $warm / 5, 1)];
        }
        foreach (array_chunk($days, 500) as $chunk) {
            DB::table('weather_days')->insert($chunk);
        }

        return $id;
    }

    /** @param list<LandUnit> $areas @param list<float> $soil */
    private function imagery(Farm $farm, array $areas, array $soil, int $year, int $n): void
    {
        foreach (['03-10', '04-15', '05-20'] as $day) {
            $scene = (string) Str::uuid7();
            DB::table('imagery_scenes')->insert(['id' => $scene, 'organization_id' => $farm->organization_id, 'farm_id' => $farm->id, 'scene_key' => "demo-{$year}-{$day}", 'acquired_at' => "{$year}-{$day} 07:30", 'acquired_on' => "{$year}-{$day}", 'usable' => true]);
            DB::table('imagery_stats')->insert(array_map(fn (LandUnit $a, float $s) => ['id' => (string) Str::uuid7(), 'organization_id' => $farm->organization_id, 'farm_id' => $farm->id, 'land_unit_id' => $a->id,
                'imagery_scene_id' => $scene, 'acquired_on' => "{$year}-{$day}", 'index' => 'ndvi', 'mean' => round(0.55 * $s + mt_rand(-25, 25) / 1000, 4), 'pixels' => 70], $areas, $soil));
        }
    }

    /**
     * A soil sample of each area in January and a leaf sample in April. Organic matter follows
     * how good the soil is and leaf nitrogen how well the trees did, the compound fertilizer
     * included; pH and potassium have nothing to do with the yield.
     *
     * @param  list<LandUnit>  $areas  @param list<float> $soil @param array<int, list<float>> $growth
     */
    private function tests(Farm $farm, array $areas, array $soil, array $growth): void
    {
        foreach ($growth as $y => $grew) {
            foreach ($areas as $i => $area) {
                $sample = LabTest::query()->create(['farm_id' => $farm->id, 'kind' => 'soil', 'land_unit_id' => $area->id, 'sampled_on' => "{$y}-01-12", 'depth_from_cm' => 0, 'depth_to_cm' => 30]);
                $sample->results()->createMany([
                    ['measurement' => 'ph', 'method' => 'one_to_two_and_half', 'value' => 7.8 + mt_rand(-40, 40) / 100],
                    ['measurement' => 'organic_matter', 'value' => round(1.6 + ($soil[$i] - 1) * 5 + mt_rand(-10, 10) / 100, 2)],
                    ['measurement' => 'potassium', 'method' => 'ammonium_acetate', 'value' => 220 + mt_rand(-60, 60)],
                ]);
                $leaves = LabTest::query()->create(['farm_id' => $farm->id, 'kind' => 'leaf', 'land_unit_id' => $area->id, 'crop_id' => $this->crop, 'sampled_on' => "{$y}-04-08"]);
                $leaves->results()->create(['measurement' => 'nitrogen', 'value' => round(1.2 + ($grew[$i] - 1) * 2 + mt_rand(-10, 10) / 100, 2)]);
            }
        }
    }

    /** Powdery mildew that starts at one tree and moves to its neighbours, week by week. */
    private function disease(Farm $farm, LandUnit $area): void
    {
        $condition = DB::table('health_conditions')->whereNull('organization_id')->where('code', 'powdery_mildew')->value('id') ?? DB::table('health_conditions')->whereNull('organization_id')->value('id');
        $trees = DB::table('plants')->where('land_unit_id', $area->id)->orderBy('row_no')->orderBy('position_no')->pluck('id')->all();
        $number = (int) DB::table('health_cases')->where('organization_id', $farm->organization_id)->max('number');
        // Tree numbers in the grid (8 to a row), weeks ago reported, days until closed.
        foreach ([[[9], 16, 20], [[10, 17], 14, 24], [[18, 11], 11, 30], [[19, 26], 8, 21], [[9], 6, null], [[27, 20], 4, null], [[28], 2, null]] as [$places, $weeks, $closed]) {
            $on = now()->subWeeks($weeks)->toImmutable();
            $end = $closed !== null ? $on->addDays($closed) : null;
            $case = (string) Str::uuid7();
            DB::table('health_cases')->insert(['id' => $case, 'organization_id' => $farm->organization_id, 'farm_id' => $farm->id, 'number' => ++$number, 'target' => 'plants', 'land_unit_id' => $area->id, 'crop_id' => $this->crop,
                'source' => CaseSource::Report->value, 'status' => $end ? 'closed' : 'treating', 'severity' => 'moderate', 'priority' => 'normal', 'opened_at' => $on, 'closed_at' => $end, 'outcome' => $end ? 'resolved' : null, 'created_at' => $on, 'updated_at' => $on]);
            DB::table('health_case_plants')->insert(array_map(fn (int $t) => ['health_case_id' => $case, 'plant_id' => $trees[$t]], $places));
            DB::table('diagnoses')->insert(['id' => (string) Str::uuid7(), 'health_case_id' => $case, 'health_condition_id' => $condition, 'confidence' => 'high', 'status' => 'confirmed', 'created_at' => $on, 'updated_at' => $on]);
            $rx = (string) Str::uuid7();
            DB::table('prescriptions')->insert(['id' => $rx, 'organization_id' => $farm->organization_id, 'farm_id' => $farm->id, 'health_case_id' => $case, 'status' => $end ? 'completed' : 'signed', 'starts_on' => $on->toDateString()]);
            DB::table('prescription_lines')->insert(['id' => (string) Str::uuid7(), 'prescription_id' => $rx, 'name' => $weeks % 2 === 0 ? 'كبريت ميكروني' : 'هكساكونازول']);
            DB::table('prescription_applications')->insert(['id' => (string) Str::uuid7(), 'prescription_id' => $rx, 'sequence' => 1, 'due_on' => $on->addDay()->toDateString(), 'status' => 'done', 'applied_at' => $on->addDay()]);
        }
    }

    private function fruit(Farm $farm, LandUnit $area, int $year): void
    {
        $base = ['organization_id' => $farm->organization_id];
        $tree = DB::table('plants')->where('land_unit_id', $area->id)->value('id');
        DB::table('fruits')->insert([...$base, 'id' => $fruit = (string) Str::uuid7(), 'farm_id' => $farm->id, 'plant_id' => $tree, 'tag_code' => 'F'.Str::random(6), 'status' => 'growing']);
        DB::table('fruit_measurements')->insert([...$base, 'id' => (string) Str::uuid7(), 'fruit_id' => $fruit, 'measured_on' => "{$year}-05-10", 'weight_g' => 280]);
        DB::table('fruit_counts')->insert([...$base, 'id' => (string) Str::uuid7(), 'farm_id' => $farm->id, 'land_unit_id' => $area->id, 'crop_id' => $this->crop, 'stage' => 'mature', 'method' => 'sampled',
            'counted_on' => "{$year}-05-12", 'count' => 1150, 'sample_size' => 5, 'plants_total' => 48, 'estimated_total' => 11040]);
    }
}

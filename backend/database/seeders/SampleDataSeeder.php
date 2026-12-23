<?php

namespace Database\Seeders;

use App\Domains\Access\Enums\Role;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Models\MeasurementRange;
use App\Domains\Analysis\Models\TestInterval;
use App\Domains\Analysis\Services\AmountSuggestions;
use App\Domains\Analysis\Services\LabTests;
use App\Domains\Analysis\Services\SampleRequests;
use App\Domains\Analytics\Models\AnalyticsReport;
use App\Domains\Billing\Enums\BillingCycle;
use App\Domains\Billing\Enums\SubscriptionStatus;
use App\Domains\Billing\Models\Addon;
use App\Domains\Billing\Models\Package;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Billing\Services\Payments;
use App\Domains\Billing\Services\SubscriptionBilling;
use App\Domains\Billing\Services\Trials;
use App\Domains\Blueprints\Models\PlanBlueprint;
use App\Domains\Blueprints\Services\PlanStarter;
use App\Domains\Calendar\Services\StageRecorder;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\GrowthStage;
use App\Domains\Equipment\Models\Equipment;
use App\Domains\Equipment\Models\EquipmentType;
use App\Domains\Equipment\Services\EquipmentLogbook;
use App\Domains\Farms\Enums\LandUnitType;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Models\PlantNote;
use App\Domains\Farms\Models\PlantStem;
use App\Domains\Farms\Services\GeoJson;
use App\Domains\Farms\Services\GridGenerator;
use App\Domains\Farms\Services\PlantPlacement;
use App\Domains\Farms\Services\PlantStems;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Fertilization\Services\FertilizerRecorder;
use App\Domains\Harvest\Services\FruitCounter;
use App\Domains\Harvest\Services\HarvestLots;
use App\Domains\Harvest\Services\HarvestPlanner;
use App\Domains\Harvest\Services\SampleFruits;
use App\Domains\Health\Enums\CaseOutcome;
use App\Domains\Health\Enums\DiagnosisConfidence;
use App\Domains\Health\Models\HealthCondition;
use App\Domains\Health\Models\Symptom;
use App\Domains\Health\Services\HealthCases;
use App\Domains\Health\Services\Prescriptions;
use App\Domains\Inventory\Enums\MovementType;
use App\Domains\Inventory\Models\HarvestGrade;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\HarvestRecorder;
use App\Domains\Inventory\Services\InventoryLedger;
use App\Domains\Irrigation\Models\IrrigationAsset;
use App\Domains\Irrigation\Services\WateringRecorder;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Domains\Professionals\Models\VettedProfessional;
use App\Domains\Professionals\Services\Professionals;
use App\Domains\Tasks\Enums\TaskKind;
use App\Domains\Tasks\Services\TaskBoard;
use App\Domains\Tenancy\Models\Organization;
use App\Http\Presenters\MapPresenter;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Made-up records in every module, for testing by hand or in a browser. Never run by itself:
 * php artisan db:seed --class=SampleDataSeeder (after the normal seed). Every account's
 * password is "password": manager@, supervisor@, worker@, worker2@, viewer@ and
 * other@example.test (owner of a second organization), beside the DemoSeeder's accounts.
 */
class SampleDataSeeder extends Seeder
{
    private Organization $organization;

    private Farm $farm;

    /** @var array<string, User> */
    private array $users = [];

    /** @var array<string, LandUnit> */
    private array $areas = [];

    /** @var array<string, string> */
    private array $crops = [];

    /** @var array<string, InventoryItem> */
    private array $items = [];

    private Warehouse $store;

    public function run(): void
    {
        abort_if(app()->environment('production'), 403);
        if (User::query()->where('email', 'manager@example.test')->exists()) {
            return;
        }
        $this->organization = Organization::query()->where('slug', 'demo-farm')->firstOrFail();
        $this->farm = Farm::query()->withoutGlobalScopes()->where('code', 'DEMO-1')->firstOrFail();
        $this->crops = Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->pluck('id', 'code')->all();
        foreach (['admin', 'owner', 'doctor', 'engineer'] as $name) {
            $this->users[$name] = User::query()->where('email', "{$name}@example.test")->firstOrFail();
        }
        $this->platform();
        $this->members();
        $this->organization->run(function (): void {
            $this->as('owner');
            $this->map();
            $this->stock();
            $this->equipment();
            $this->plans();
            $this->fieldWork();
            $this->tests();
            $this->health();
            $this->harvests();
            $this->tasks();
            $this->reports();
        });
        $this->billing();
        $this->otherOrganization();
        Auth::logout();
    }

    private function as(string $name): User
    {
        Auth::setUser($this->users[$name]);

        return $this->users[$name];
    }

    /** Ranges and test intervals the platform's admins fill in, with round example numbers. */
    private function platform(): void
    {
        foreach ([['soil', 'ph', null, 6.0, 7.5], ['soil', 'salinity', 'saturated_paste', 0.5, 2], ['soil', 'organic_matter', null, 1.5, 5], ['soil', 'potassium', null, 150, 300],
            ['soil', 'nitrate_nitrogen', null, 15, 40], ['water', 'salinity', null, null, 1.5], ['water', 'ph', null, 6.5, 8.4], ['leaf', 'nitrogen', null, 1.1, 1.8], ['leaf', 'potassium', null, 0.6, 1.2]] as [$kind, $what, $method, $low, $high]) {
            $nutrient = in_array($what, ['potassium', 'nitrogen', 'nitrate_nitrogen'], true);
            MeasurementRange::query()->create(['kind' => $kind, 'measurement' => $what, 'method' => $method, 'low_below' => $low, 'high_above' => $high,
                'raise_percent' => $nutrient ? 25 : null, 'reduce_percent' => $nutrient ? 25 : null]);
        }
        foreach (['soil' => 24, 'water' => 12, 'leaf' => 12] as $kind => $months) {
            TestInterval::query()->create(['kind' => $kind, 'months' => $months]);
        }
        Package::query()->firstOrCreate(['code' => 'premium'], ['name_translations' => ['en' => 'Premium', 'ar' => 'المتقدمة'], 'price_monthly' => 25000, 'price_yearly' => 250000, 'currency' => 'YER', 'sort' => 2])
            ->features()->syncWithoutDetaching(Package::query()->where('code', 'basic')->first()->features->mapWithKeys(fn ($f) => [$f->id => ['id' => (string) Str::uuid7(), 'enabled' => $f->pivot->enabled, 'limit_value' => $f->pivot->limit_value]])->all());
        Package::query()->where('code', 'basic')->update(['price_monthly' => 10000, 'price_yearly' => 100000]);
        Addon::query()->update(['price_monthly' => 5000, 'price_yearly' => 50000]);
    }

    private function members(): void
    {
        $farms = Farm::query()->withoutGlobalScopes()->where('organization_id', $this->organization->id)->pluck('id')->all();
        foreach ([['manager', 'سالم المدير', Role::FarmManager], ['supervisor', 'ناصر المشرف', Role::Supervisor], ['worker', 'أحمد العامل', Role::Worker], ['worker2', 'خالد العامل', Role::Worker], ['viewer', 'منى المتابعة', Role::Viewer]] as [$key, $name, $role]) {
            $this->users[$key] = $this->member($this->organization, $key, $name, $role, $farms);
        }
        // A vetted doctor and engineer the platform can provide, and one request of each state.
        foreach ([['vet.doctor', 'د. ليلى', ProfessionalType::Doctor], ['vet.engineer', 'م. فؤاد', ProfessionalType::Engineer]] as [$key, $name, $type]) {
            $this->users[$key] = User::query()->create(['name' => $name, 'email' => "{$key}@example.test", 'password' => 'password', 'locale' => 'ar']);
            app(Professionals::class)->vet($this->users[$key], $type, ['region' => 'صنعاء', 'languages' => ['ar', 'en'], 'specialties' => 'mango, banana'], $this->users['admin']);
        }
        $this->organization->run(function (): void {
            $owner = $this->as('owner');
            $service = app(Professionals::class);
            $service->submit($this->organization, ProfessionalType::Doctor, ['farm_ids' => [$this->farm->id], 'details' => 'بقع على أوراق المانجو', 'urgency' => 'normal'], $owner);
            $request = $service->submit($this->organization, ProfessionalType::Engineer, ['farm_ids' => [$this->farm->id], 'details' => 'خطة ري وتسميد للموز', 'needs' => ['irrigation', 'fertilization']], $owner);
            $engineer = VettedProfessional::query()->where('user_id', $this->users['vet.engineer']->id)->firstOrFail();
            $service->assign($request, $engineer, $this->users['admin']);
            $doctor = VettedProfessional::query()->where('user_id', $this->users['vet.doctor']->id)->firstOrFail();
            $service->provideDirectly($doctor, $this->organization, [$this->farm->id], $this->users['admin']);
        });
    }

    /** @param list<string> $farms */
    private function member(Organization $organization, string $key, string $name, Role $role, array $farms): User
    {
        $user = User::query()->create(['name' => $name, 'email' => "{$key}@example.test", 'password' => 'password', 'locale' => 'ar']);
        $user->organizations()->attach($organization->id, ['id' => (string) Str::uuid7(), 'membership_type' => 'member', 'status' => 'active']);
        $user->forceFill(['current_organization_id' => $organization->id])->save();
        app(AccessManager::class)->assignRole($user, $organization, $role);
        if (! in_array($role, [Role::OrgOwner, Role::FarmManager], true)) {
            foreach ($farms as $farm) {
                DB::table('farm_user')->insert(['id' => (string) Str::uuid7(), 'farm_id' => $farm, 'user_id' => $user->id, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        return $user->fresh();
    }

    private function map(): void
    {
        $geo = app(GeoJson::class);
        $rect = fn (float $lon, float $lat, float $w, float $h) => $geo->toGeometry(['type' => 'Polygon', 'coordinates' => [[[$lon, $lat], [$lon + $w, $lat], [$lon + $w, $lat + $h], [$lon, $lat + $h], [$lon, $lat]]]], ['Polygon']);
        $field = LandUnit::query()->where('farm_id', $this->farm->id)->where('code', 'F1')->firstOrFail();
        $this->areas['mango'] = LandUnit::query()->where('farm_id', $this->farm->id)->where('code', 'B1')->firstOrFail();
        $this->areas['pomegranate'] = LandUnit::query()->where('farm_id', $this->farm->id)->where('code', 'B2')->firstOrFail();
        $south = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => LandUnitType::Field, 'name' => 'الحقل الجنوبي', 'code' => 'F2', 'geometry' => $rect(44.2000, 15.3480, 0.0040, 0.0018)]);
        foreach ([['banana', 'قطعة الموز', 'B3', 44.2001], ['qat', 'قطعة القات', 'B4', 44.2011], ['coffee', 'قطعة البن', 'B5', 44.2021]] as [$key, $name, $code, $lon]) {
            $this->areas[$key] = LandUnit::query()->create(['farm_id' => $this->farm->id, 'parent_id' => $south->id, 'type' => LandUnitType::Block, 'name' => $name, 'code' => $code, 'geometry' => $rect($lon, 15.3481, 0.0008, 0.0015)]);
        }
        // Sown sections: their plants are not on the map one by one.
        $this->areas['tomato'] = LandUnit::query()->create(['farm_id' => $this->farm->id, 'parent_id' => $south->id, 'type' => LandUnitType::Section, 'name' => 'بيت الطماطم', 'code' => 'S1',
            'geometry' => $rect(44.2031, 15.3481, 0.0008, 0.0007), 'crop_id' => $this->crops['tomato'], 'planted_on' => now()->subDays(60)->toDateString()]);
        $this->areas['field'] = $field;

        Plant::query()->where('land_unit_id', $this->areas['mango']->id)->get()->each(fn (Plant $p) => $p->update(['crop_id' => $this->crops['mango'], 'planted_at' => '2018-03-01', 'height_cm' => 380]));
        foreach (['pomegranate' => '2020-02-15', 'banana' => '2025-04-01', 'qat' => '2016-01-01', 'coffee' => null] as $key => $planted) {
            $polygon = app(MapPresenter::class)->geometry($this->areas[$key]->fresh()->geometry);
            $points = app(GridGenerator::class)->generate($polygon['coordinates'], $key === 'qat' ? 6 : 9, $key === 'qat' ? 5 : 8, 0, 3);
            app(PlantPlacement::class)->insert($this->farm, array_map(fn (array $p) => [...$p, 'land_unit_id' => $this->areas[$key]->id, 'crop_id' => $this->crops[$key], 'planted_at' => $planted], $points), 'seed');
        }
        app(PlantStems::class)->seedMothers($this->farm);
        $mats = Plant::query()->where('land_unit_id', $this->areas['banana']->id)->orderBy('row_no')->orderBy('position_no')->limit(4)->get();
        foreach ($mats as $i => $mat) {
            app(PlantStems::class)->add($mat, ['sucker_type' => 'sword', 'appeared_on' => now()->subDays(40)->toDateString(), 'role' => 'daughter'], $this->users['owner']);
            if ($i < 2) {
                $mother = PlantStem::query()->where('plant_id', $mat->id)->where('role', 'mother')->firstOrFail();
                app(PlantStems::class)->update($mother, ['stage' => 'bunch_emerged', 'bunch_emerged_on' => now()->subDays(80)->toDateString(), 'hands' => 9, 'fingers' => 140]);
            }
        }
        app(PlantStems::class)->desucker($this->farm, $mats->pluck('id')->all(), ['done_on' => now()->subDays(20)->toDateString(), 'removed_count' => 3], $this->users['owner']);

        foreach ([['well', 'البئر الرئيسية', ['type' => 'Point', 'coordinates' => [44.2005, 15.3499]], ['depth_m' => 180, 'flow_rate_m3h' => 25]], ['tank', 'خزان الري', ['type' => 'Point', 'coordinates' => [44.2012, 15.3499]], ['capacity_m3' => 200]],
            ['pump', 'مضخة البئر', ['type' => 'Point', 'coordinates' => [44.2006, 15.3499]], ['flow_rate_m3h' => 22]], ['valve', 'محبس المانجو', ['type' => 'Point', 'coordinates' => [44.2008, 15.3501]], []],
            ['pipe', 'الخط الرئيسي', ['type' => 'LineString', 'coordinates' => [[44.2005, 15.3499], [44.2038, 15.3499]]], ['diameter_mm' => 110]]] as [$type, $name, $shape, $more]) {
            $this->areas["asset_{$type}"] = IrrigationAsset::query()->create(['farm_id' => $this->farm->id, 'type' => $type, 'name' => $name, 'geometry' => $geo->toGeometry($shape, [$shape['type']]), ...$more]);
        }
        $this->areas['asset_valve']->landUnits()->sync([$this->areas['mango']->id]);

        $tree = Plant::query()->where('land_unit_id', $this->areas['mango']->id)->firstOrFail();
        PlantNote::query()->create(['farm_id' => $this->farm->id, 'plant_id' => $tree->id, 'observed_on' => now()->subDays(5)->toDateString(), 'body' => 'نمو جديد بعد التقليم']);
    }

    private function stock(): void
    {
        $this->store = Warehouse::query()->create(['name' => 'المخزن الرئيسي', 'farm_id' => $this->farm->id]);
        $shared = Warehouse::query()->create(['name' => 'المخزن المشترك']);
        foreach (['درجة أولى', 'درجة ثانية'] as $i => $name) {
            HarvestGrade::query()->create(['name' => $name, 'sort' => $i]);
        }
        $ledger = app(InventoryLedger::class);
        foreach ([
            'npk' => ['سماد مركب 20-20-20', 'fertilizer', 'mass', 'kg', 500, 450000, ['n_pct' => 20, 'p_pct' => 20, 'k_pct' => 20]],
            'urea' => ['يوريا 46', 'fertilizer', 'mass', 'kg', 800, 400000, ['n_pct' => 46]],
            'mkp' => ['سلفات بوتاسيوم 50', 'fertilizer', 'mass', 'kg', 300, 330000, ['k_pct' => 50, 'phi_days' => 0]],
            'copper' => ['أوكسي كلورو النحاس', 'pesticide', 'mass', 'kg', 20, 120000, ['active_ingredient' => 'copper oxychloride', 'phi_days' => 14, 'rei_hours' => 48]],
            'sulfur' => ['كبريت قابل للبلل', 'pesticide', 'mass', 'kg', 30, 90000, ['active_ingredient' => 'sulfur', 'phi_days' => 7, 'rei_hours' => 24]],
            'diesel' => ['ديزل', 'fuel', 'volume', 'l', 1000, 1100000, []],
            'oil' => ['زيت محرك', 'other', 'volume', 'l', 40, 160000, ['reorder_level' => 60]],
        ] as $key => [$name, $type, $dimension, $unit, $quantity, $cost, $more]) {
            $this->items[$key] = InventoryItem::query()->firstOrCreate(['name' => $name, 'type' => $type], ['dimension' => $dimension, 'default_unit' => $unit, ...$more]);
            $ledger->record($this->store, $this->items[$key], MovementType::Purchase, ['quantity' => $quantity, 'unit' => $unit, 'total_cost' => $cost, 'occurred_at' => now()->subMonths(3), 'counterparty' => 'مؤسسة الزراعة']);
        }
        $ledger->transfer($this->store, $shared, $this->items['diesel'], ['quantity' => 100, 'unit' => 'l', 'occurred_at' => now()->subMonth()]);
        $ledger->record($this->store, $this->items['urea'], MovementType::Spoilage, ['quantity' => 5, 'unit' => 'kg', 'notes' => 'رطوبة']);
    }

    private function equipment(): void
    {
        $types = EquipmentType::query()->withoutGlobalScopes()->pluck('id')->all();
        $tractor = Equipment::query()->create(['farm_id' => $this->farm->id, 'equipment_type_id' => $types[0], 'name' => 'جرار ماسي', 'make' => 'Massey', 'model' => '290', 'year' => 2015, 'purchase_cost' => 9000000,
            'tracks_hours' => true, 'service_interval_hours' => 250, 'remind_before_hours' => 20]);
        Equipment::query()->create(['farm_id' => $this->farm->id, 'equipment_type_id' => $types[1] ?? $types[0], 'name' => 'مرش ظهري', 'status' => 'in_repair']);
        $log = app(EquipmentLogbook::class);
        $log->recordReading($tractor, ['hours' => 120, 'read_at' => now()->subMonths(2)]);
        $log->recordMaintenance($tractor->fresh(), ['kind' => 'service', 'performed_on' => now()->subMonth()->toDateString(), 'hours' => 180, 'labor_cost' => 15000, 'performed_by' => 'ورشة الأمل', 'description' => 'تغيير زيت',
            'parts' => [['item_id' => $this->items['oil']->id, 'warehouse_id' => $this->store->id, 'quantity' => 8, 'unit' => 'l']]]);
        $log->recordReading($tractor->fresh(), ['hours' => 415]); // past the reminder
    }

    private function plans(): void
    {
        $owner = $this->as('owner');
        $starter = app(PlanStarter::class);
        foreach (['mango', 'banana', 'tomato'] as $code) {
            foreach (PlanBlueprint::query()->where('crop_id', $this->crops[$code])->where('is_active', true)->get()->unique('kind') as $blueprint) {
                $plan = $starter->start($blueprint, $this->farm);
                if ($plan instanceof FertilizationPlan && $code === 'mango') {
                    $plan->approve($this->users['engineer'], 'مناسبة');
                }
            }
        }
        // A plan of the farm's own that uses a product in stock.
        $plan = FertilizationPlan::query()->create(['farm_id' => $this->farm->id, 'crop_id' => $this->crops['mango'], 'name' => 'خطة المانجو الخاصة', 'created_by' => $owner->id]);
        $line = $plan->lines()->create(['item_id' => $this->items['mkp']->id, 'method' => 'soil', 'timing' => 'قبل الإزهار', 'every_days' => 30]);
        $line->amounts()->create(['land_unit_id' => $this->areas['mango']->id, 'quantity' => 24, 'unit' => 'kg']);
    }

    private function fieldWork(): void
    {
        $this->as('worker');
        foreach (range(1, 6) as $week) {
            app(WateringRecorder::class)->record($this->farm, ['land_unit_id' => $this->areas['mango']->id, 'watered_on' => now()->subWeeks($week)->toDateString(), 'method' => 'drip', 'hours' => 3, 'litres' => 18000, 'irrigation_asset_id' => $this->areas['asset_well']->id]);
            app(WateringRecorder::class)->record($this->farm, ['land_unit_id' => $this->areas['tomato']->id, 'watered_on' => now()->subWeeks($week)->toDateString(), 'method' => 'drip', 'hours' => 1]);
        }
        app(FertilizerRecorder::class)->record($this->farm, ['item_id' => $this->items['npk']->id, 'method' => 'soil', 'warehouse_id' => $this->store->id, 'applied_on' => now()->subDays(25)->toDateString(),
            'areas' => [['land_unit_id' => $this->areas['mango']->id, 'quantity' => 40, 'unit' => 'kg'], ['land_unit_id' => $this->areas['banana']->id, 'quantity' => 30, 'unit' => 'kg']]]);
        foreach (['mango', 'tomato', 'banana'] as $code) {
            $stage = GrowthStage::query()->where('crop_id', $this->crops[$code])->orderBy('sort')->skip(1)->first();
            app(StageRecorder::class)->record($this->farm, ['observed_on' => now()->subDays(4)->toDateString(), 'growth_stage_id' => $stage->id, 'land_unit_id' => $this->areas[$code]->id, 'crop_id' => $this->crops[$code]]);
        }
        $this->as('owner');
    }

    private function tests(): void
    {
        $tests = app(LabTests::class);
        $engineer = $this->as('engineer');
        foreach ([400 => [7.9, 130, 3.1], 30 => [7.7, 120, 2.8]] as $ago => [$ph, $k, $ec]) {
            $test = $tests->create($this->farm, $engineer, AnalysisKind::Soil, ['land_unit_id' => $this->areas['mango']->id, 'sampled_on' => now()->subDays($ago)->toDateString(), 'depth_from_cm' => 0, 'depth_to_cm' => 30, 'spots' => 10, 'lab_name' => 'مختبر صنعاء'],
                ['ph' => ['value' => $ph, 'method' => 'one_to_two_and_half'], 'potassium' => ['value' => $k, 'method' => 'ammonium_acetate'], 'salinity' => ['value' => $ec, 'method' => 'saturated_paste'], 'organic_matter' => ['value' => 1.1]]);
        }
        $tests->review($test, $engineer, 'البوتاسيوم منخفض: زيادة الكمية في الدفعة القادمة.');
        app(AmountSuggestions::class)->refresh($test->fresh());
        $tests->create($this->farm, $engineer, AnalysisKind::Water, ['irrigation_asset_id' => $this->areas['asset_well']->id, 'sampled_on' => now()->subDays(500)->toDateString()], ['salinity' => ['value' => 1.9], 'ph' => ['value' => 7.4], 'sodium' => ['value' => 140]]);
        $tests->create($this->farm, $engineer, AnalysisKind::Leaf, ['land_unit_id' => $this->areas['mango']->id, 'crop_id' => $this->crops['mango'], 'sampled_on' => now()->subDays(28)->toDateString()], ['nitrogen' => ['value' => 0.9], 'potassium' => ['value' => 0.5]]);
        app(SampleRequests::class)->request($this->farm, $engineer, AnalysisKind::Soil, ['land_unit_id' => $this->areas['banana']->id, 'due_on' => now()->addDays(3)->toDateString(), 'request_note' => 'قبل التسميد'], [$this->users['worker']->id]);
        app(SampleRequests::class)->request($this->farm, $engineer, AnalysisKind::Leaf, ['land_unit_id' => $this->areas['coffee']->id, 'crop_id' => $this->crops['coffee'], 'due_on' => now()->subDays(2)->toDateString()]);
    }

    private function health(): void
    {
        $cases = app(HealthCases::class);
        $scripts = app(Prescriptions::class);
        $symptoms = Symptom::query()->withoutGlobalScopes()->whereNull('organization_id')->limit(6)->pluck('id')->all();
        $trees = Plant::query()->where('land_unit_id', $this->areas['mango']->id)->orderBy('row_no')->orderBy('position_no')->pluck('id')->all();
        $condition = fn (string $code) => HealthCondition::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->value('id') ?? HealthCondition::query()->withoutGlobalScopes()->whereNull('organization_id')->value('id');
        $worker = $this->as('worker');
        $new = $cases->open($this->farm, $worker, ['target' => 'area', 'land_unit_id' => $this->areas['tomato']->id, 'symptom_ids' => array_slice($symptoms, 0, 2), 'severity' => 'severe', 'priority' => 'urgent', 'description' => 'ذبول مفاجئ في البيت'], [$this->photo('case-new', 190, 60, 40)]);
        $open = [];
        foreach ([[0, 1], [6, 7], [12], [20, 21]] as $i => $rows) {
            $open[$i] = $cases->open($this->farm, $worker, ['target' => 'plants', 'plant_ids' => array_values(array_intersect_key($trees, array_flip($rows))), 'symptom_ids' => array_slice($symptoms, $i, 2), 'severity' => ['low', 'moderate', 'severe', 'moderate'][$i], 'description' => 'بقع على الأوراق'], [$this->photo("case-{$i}", 60, 120 + $i * 20, 50)]);
        }
        $doctor = $this->as('doctor');
        foreach ([1, 2, 3] as $i) {
            $cases->examine($open[$i]->fresh(), $doctor, ['examined_on' => now()->toDateString(), 'severity' => 'moderate', 'percent_affected' => 20, 'notes' => 'إصابة على الأوراق الحديثة', 'symptom_ids' => [$symptoms[1]]]);
            $cases->diagnose($open[$i]->fresh(), $doctor, $condition('powdery_mildew'), DiagnosisConfidence::High, null, true);
        }
        $cases->addLabSample($open[1]->fresh(), $doctor, ['sample_type' => 'leaf', 'collected_on' => now()->toDateString(), 'lab_name' => 'مختبر صنعاء']);
        foreach ([2, 3] as $i) {
            $draft = $scripts->draft($open[$i]->fresh(), $doctor);
            $draft->update(['applications' => 2, 'interval_days' => 10]);
            $draft->lines()->create(['item_id' => $this->items['sulfur']->id, 'name' => $this->items['sulfur']->name, 'dose' => 3, 'dose_unit' => 'g_per_l', 'method' => 'spray']);
            $signed = $scripts->sign($draft->fresh(), $doctor, [$this->users['worker']->id]);
            if ($i === 2) {
                $scripts->record($signed->applicationRuns()->orderBy('sequence')->first(), $this->as('worker'), ['applied_on' => now()->toDateString(), 'warehouse_id' => $this->store->id, 'items' => [$signed->lines()->first()->id => ['quantity' => 0.5, 'unit' => 'kg']]]);
                $this->as('doctor');
            }
        }
        $scripts->draft($open[1]->fresh(), $doctor);
        $closed = $cases->open($this->farm, $doctor, ['target' => 'plants', 'plant_ids' => [$trees[30]], 'severity' => 'low', 'description' => 'اصفرار بسيط']);
        $cases->close($closed, $doctor, CaseOutcome::NotAProblem, 'اصفرار طبيعي');
        $this->as('owner');
    }

    private function harvests(): void
    {
        $owner = $this->as('owner');
        $recorder = app(HarvestRecorder::class);
        $grade = HarvestGrade::query()->orderBy('sort')->first();
        $cut = $recorder->record($this->farm, ['harvested_on' => now()->subDays(45)->toDateString(), 'land_unit_id' => $this->areas['qat']->id, 'flush_trigger' => 'irrigation', 'lots' => [['quantity' => 80, 'unit' => 'kg', 'warehouse_id' => $this->store->id, 'sold_to' => 'سوق القات', 'sale_price' => 960000]]]);
        $recorder->record($this->farm, ['harvested_on' => now()->subDays(8)->toDateString(), 'land_unit_id' => $this->areas['qat']->id, 'flush_trigger' => 'rain', 'lots' => [['quantity' => 70, 'unit' => 'kg', 'warehouse_id' => $this->store->id]]]);
        $picked = $recorder->record($this->farm, ['harvested_on' => now()->subDays(12)->toDateString(), 'land_unit_id' => $this->areas['pomegranate']->id, 'lots' => [
            ['quantity' => 400, 'unit' => 'kg', 'warehouse_id' => $this->store->id, 'harvest_grade_id' => $grade->id], ['quantity' => 150, 'unit' => 'kg', 'warehouse_id' => $this->store->id]]]);
        app(HarvestLots::class)->takeOut($picked->lots->first(), ['type' => 'sale', 'quantity' => 250, 'unit' => 'kg', 'occurred_at' => now()->subDays(10), 'total_price' => 200000, 'counterparty' => 'سوق علي محسن']);
        $wrong = $recorder->record($this->farm, ['harvested_on' => now()->subDays(3)->toDateString(), 'land_unit_id' => $this->areas['coffee']->id, 'lots' => [['quantity' => 10, 'unit' => 'kg', 'warehouse_id' => $this->store->id]]]);
        app(HarvestLots::class)->cancel($wrong, 'سجل بالخطأ', $owner);

        $trees = Plant::query()->where('land_unit_id', $this->areas['pomegranate']->id)->limit(3)->get();
        $counter = app(FruitCounter::class);
        $counter->countArea($this->farm, $this->areas['pomegranate'], ['method' => 'sampled', 'stage' => 'young', 'counted_on' => now()->subDays(20)->toDateString(), 'samples' => $trees->map(fn (Plant $p, int $i) => ['plant_id' => $p->id, 'count' => 60 + $i * 5])->all()]);
        $counter->countPlant($this->farm, $trees[0], ['stage' => 'mature', 'counted_on' => now()->subDays(2)->toDateString(), 'count' => 72]);
        foreach (app(SampleFruits::class)->tag($this->farm, $trees[0], ['count' => 3, 'position' => 'شمال', 'set_on' => now()->subDays(60)->toDateString()]) as $i => $fruit) {
            foreach ([30, 15, 1] as $n => $ago) {
                app(SampleFruits::class)->measure($fruit, ['measured_on' => now()->subDays($ago)->toDateString(), 'diameter_mm' => 30 + $n * 15 + $i, 'weight_g' => 60 + $n * 90], $n === 2 && $i === 0 ? $this->photo('fruit', 200, 40, 50) : null);
            }
        }
        $planner = app(HarvestPlanner::class);
        $planner->plan($this->farm, ['land_unit_id' => $this->areas['pomegranate']->id, 'planned_on' => now()->addDays(5)->toDateString(), 'avg_fruit_g' => 250], [$this->users['worker']->id], $owner);
        $planner->plan($this->farm, ['land_unit_id' => $this->areas['qat']->id, 'planned_on' => now()->subDays(1)->toDateString(), 'expected_kg' => 75, 'repeat_every_days' => 40], [], $owner);
    }

    private function tasks(): void
    {
        $owner = $this->as('owner');
        $board = app(TaskBoard::class);
        foreach ([['تنظيف قنوات الري', 'mango', -3, null], ['تقليم الرمان', 'pomegranate', 0, null], ['فحص المحابس', null, 4, 7], ['مهمة بلا موعد', null, null, null]] as [$title, $area, $days, $repeat]) {
            $board->create($this->farm, $this->organization->id, ['title' => $title, 'description' => 'مهمة تجريبية', 'kind' => TaskKind::General, 'land_unit_id' => $area ? $this->areas[$area]->id : null,
                'due_on' => $days !== null ? now()->addDays($days)->toDateString() : null, 'repeat_every_days' => $repeat], [$this->users['worker']->id, ...($days === 0 ? [$this->users['worker2']->id] : [])], $owner);
        }
        $done = $board->create($this->farm, $this->organization->id, ['title' => 'جمع الأوراق الجافة', 'kind' => TaskKind::General], [$this->users['worker']->id], $owner);
        $board->complete($done, $this->users['worker']);
        $board->createDueFertilizationTasks();
        $board->createDueIrrigationTasks();
    }

    private function reports(): void
    {
        foreach (['labour' => 60000, 'fuel' => 45000, 'water' => 20000] as $category => $amount) {
            DB::table('farm_costs')->insert(['id' => (string) Str::uuid7(), 'organization_id' => $this->organization->id, 'farm_id' => $this->farm->id, 'category' => $category, 'amount' => $amount, 'currency' => 'YER', 'spent_on' => now()->subDays(20)->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        }
        $large = Farm::query()->where('code', 'DEMO-A1')->first();
        if ($large) {
            AnalyticsReport::query()->create(['farm_id' => $large->id, 'name' => 'تقرير شهري', 'group_by' => 'season', 'measures' => ['yield'], 'schedule' => 'monthly', 'recipients' => [$this->users['owner']->id], 'created_by' => $this->users['owner']->id]);
        }
    }

    /** Farms in every billing state, with a paid, a waiting and a rejected payment. */
    private function billing(): void
    {
        $owner = $this->as('owner');
        $basic = Package::query()->where('code', 'basic')->firstOrFail();
        $addon = Addon::query()->where('code', 'fruit_tracking')->firstOrFail();
        $this->organization->run(function () use ($owner, $basic, $addon): void {
            $farms = [];
            foreach (['TRIAL' => 'مزرعة التجربة المجانية', 'WAIT' => 'مزرعة بانتظار الدفع', 'READ' => 'مزرعة منتهية', 'GRACE' => 'مزرعة في المهلة'] as $code => $name) {
                $farms[$code] = Farm::query()->create(['name' => $name, 'code' => $code, 'timezone' => 'Asia/Aden']);
            }
            app(Trials::class)->start($farms['TRIAL'], $this->users['admin'], 14);
            $invoice = app(SubscriptionBilling::class)->order($farms['WAIT'], $basic, [$addon->id], BillingCycle::Monthly, $owner);
            $payments = app(Payments::class);
            $bad = $payments->submit($invoice, ['amount' => 100, 'method' => 'cash', 'paid_on' => now()->toDateString()], $owner);
            $payments->reject($bad, $this->users['admin'], 'المبلغ غير صحيح');
            $payments->submit($invoice->fresh(), ['amount' => $invoice->total, 'method' => 'bank_transfer', 'reference' => 'TX-1', 'paid_on' => now()->toDateString()], $owner, $this->photo('receipt', 240, 240, 230));
            foreach (['READ' => ['status' => SubscriptionStatus::Expired, 'ends_at' => now()->subDays(40)], 'GRACE' => ['status' => SubscriptionStatus::Grace, 'ends_at' => now()->subDays(2), 'grace_ends_at' => now()->addDays(5)]] as $code => $state) {
                Subscription::query()->create(['farm_id' => $farms[$code]->id, 'package_id' => $basic->id, 'starts_at' => now()->subDays(70), ...$state]);
            }
        });
        // One paid invoice.
        $this->organization->run(function () use ($owner): void {
            $farm = Farm::query()->where('code', 'GRACE')->firstOrFail();
            $invoice = app(SubscriptionBilling::class)->renew($farm, $owner);
            $payment = app(Payments::class)->submit($invoice, ['amount' => 5000, 'method' => 'cash', 'paid_on' => now()->toDateString()], $owner);
            app(Payments::class)->approve($payment, $this->users['admin']);
        });
    }

    private function otherOrganization(): void
    {
        $other = Organization::query()->create(['slug' => 'other-farm', 'name' => 'مزارع أخرى', 'default_locale' => 'en']);
        $this->users['other'] = $this->member($other, 'other', 'مالك آخر', Role::OrgOwner, []);
        $other->run(function (): void {
            $this->as('other');
            $farm = Farm::query()->create(['name' => 'Other farm', 'code' => 'OTHER-1', 'timezone' => 'Asia/Aden']);
            Subscription::query()->create(['farm_id' => $farm->id, 'package_id' => Package::query()->where('code', 'basic')->value('id'), 'status' => SubscriptionStatus::Active, 'starts_at' => now()->subDay(), 'ends_at' => now()->addYear()]);
            app(PlantPlacement::class)->insert($farm, [['longitude' => 44.3, 'latitude' => 15.4, 'row_no' => 1, 'position_no' => 1]], 'seed');
        });
    }

    /** A plain drawn picture that stands in for a photo. */
    private function photo(string $name, int $r, int $g, int $b): UploadedFile
    {
        $image = imagecreatetruecolor(1200, 900);
        imagefill($image, 0, 0, imagecolorallocate($image, $r, $g, $b));
        for ($i = 0; $i < 40; $i++) {
            imagefilledellipse($image, crc32($name.$i) % 1200, crc32($i.$name) % 900, 60, 40, imagecolorallocate($image, ($r + $i * 5) % 255, ($g + 40) % 255, $b));
        }
        $path = tempnam(sys_get_temp_dir(), 'photo').'.jpg';
        imagejpeg($image, $path, 85);

        return new UploadedFile($path, "{$name}.jpg", 'image/jpeg', null, true);
    }
}

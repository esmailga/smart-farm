<?php

namespace Tests\Feature\Panels;

use App\Domains\Access\Enums\Role;
use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Models\MeasurementRange;
use App\Domains\Analysis\Models\TestInterval;
use App\Domains\Analysis\Services\LabTests;
use App\Domains\Analysis\Services\SampleRequests;
use App\Domains\Billing\Models\Package;
use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Blueprints\Models\BlueprintLink;
use App\Domains\Blueprints\Models\PlanBlueprint;
use App\Domains\Blueprints\Services\BlueprintUpdates;
use App\Domains\Blueprints\Services\PlanStarter;
use App\Domains\Calendar\Models\CropCalendar;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Equipment\Models\Equipment;
use App\Domains\Equipment\Models\EquipmentType;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Health\Enums\DiagnosisConfidence;
use App\Domains\Health\Models\HealthCondition;
use App\Domains\Health\Models\Symptom;
use App\Domains\Health\Services\HealthCases;
use App\Domains\Health\Services\Prescriptions;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Org\Resources\FarmResource\Pages\CreateFarm;
use App\Filament\Org\Resources\SeasonResource\Pages\CreateSeason;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Opens every panel page in Arabic and English and checks direction, status and that
 * no raw translation key (e.g. "fields.name") is visible.
 */
class PanelsTest extends TestCase
{
    private const OUR_TRANSLATION_FILES = 'app|fields|sections|resources|enums|activity|actions|messages|reports|web|benchmarks';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
    }

    #[Test]
    #[DataProvider('locales')]
    public function every_admin_page_renders(string $locale): void
    {
        $admin = User::factory()->platformAdmin()->create(['locale' => $locale]);
        $organization = Organization::factory()->create();
        $farm = $this->farmFor($organization);
        $subscription = $this->subscribe($farm);
        // The farm's own entry: some seeded entries hold codes like "reports.standard" that look like translation keys.
        $activity = Activity::query()->where('subject_type', $farm->getMorphClass())->where('subject_id', $farm->id)->oldest('id')->firstOrFail();
        $blueprints = collect(['fertilization_plan' => 'soil', 'irrigation_plan' => 'drip'])->map(function (string $method, string $kind): PlanBlueprint {
            $blueprint = PlanBlueprint::query()->create([
                'kind' => $kind, 'crop_id' => Crop::query()->where('code', 'mango')->value('id'), 'name' => ['ar' => 'نموذج', 'en' => 'Blueprint'],
            ]);
            $blueprint->lines()->create(['method' => $method, 'every_days' => 3] + ($method === 'soil'
                ? ['product' => ['ar' => 'يوريا', 'en' => 'Urea'], 'quantity' => 200, 'unit' => 'g', 'basis' => 'per_tree'] : []));

            return $blueprint;
        });
        $clientPlan = app(PlanStarter::class)->start($blueprints['fertilization_plan'], $farm);
        $clientCrop = Crop::query()->where('code', 'mango')->firstOrFail()->customizeFor($organization->id);

        $range = MeasurementRange::query()->create(['kind' => 'soil', 'measurement' => 'phosphorus', 'method' => 'olsen', 'low_below' => 10, 'high_above' => 25]);

        $interval = TestInterval::query()->create(['kind' => 'soil', 'months' => 12]);

        $urls = [
            '/admin',
            '/admin/organizations', '/admin/organizations/create', "/admin/organizations/{$organization->id}/edit",
            '/admin/users', '/admin/users/create', "/admin/users/{$admin->id}/edit",
            '/admin/packages', '/admin/packages/create', '/admin/packages/'.Package::query()->value('id').'/edit',
            '/admin/addons', '/admin/addons/create',
            '/admin/features',
            '/admin/subscriptions', '/admin/subscriptions/create', "/admin/subscriptions/{$subscription->id}/edit",
            '/admin/units', '/admin/units/create',
            '/admin/unit-overrides', '/admin/unit-overrides/create',
            '/admin/image-uploads', '/admin/activities', "/admin/activities/{$activity->id}",
            '/admin/crops', '/admin/crops/create', '/admin/crops/'.Crop::query()->where('code', 'coffee')->value('id').'/edit',
            '/admin/crop-calendars', '/admin/crop-calendars/create',
            '/admin/crop-calendars/'.CropCalendar::query()->withoutGlobalScopes()->whereNull('organization_id')->value('id').'/edit',
            '/admin/fertilization-blueprints', '/admin/fertilization-blueprints/create', "/admin/fertilization-blueprints/{$blueprints['fertilization_plan']->id}/edit",
            '/admin/irrigation-blueprints', '/admin/irrigation-blueprints/create', "/admin/irrigation-blueprints/{$blueprints['irrigation_plan']->id}/edit",
            '/admin/client-plans', "/admin/client-plans/{$clientPlan->id}", "/admin/client-plans/{$clientCrop->id}",
            '/admin/measurement-ranges', '/admin/measurement-ranges/create', "/admin/measurement-ranges/{$range->id}/edit",
            '/admin/test-intervals', '/admin/test-intervals/create', "/admin/test-intervals/{$interval->id}/edit",
            '/admin/symptoms', '/admin/symptoms/create', '/admin/symptoms/'.Symptom::query()->where('code', 'leaf_curl')->value('id').'/edit',
            '/admin/health-conditions', '/admin/health-conditions/create',
            '/admin/health-conditions/'.HealthCondition::query()->where('code', 'powdery_mildew')->value('id').'/edit',
        ];

        foreach ($urls as $url) {
            $this->assertPageIsLocalized($this->actingAs($admin->fresh())->get($url), $locale, $url);
        }
    }

    #[Test]
    #[DataProvider('locales')]
    public function every_organization_page_renders(string $locale): void
    {
        $organization = Organization::factory()->create();
        $owner = $this->memberOf($organization, Role::OrgOwner, ['locale' => $locale]);
        $farm = $this->farmFor($organization);
        $membership = $organization->memberships()->firstOrFail();
        $base = "/org/{$organization->slug}";
        tenancy()->initialize($organization);
        $equipment = Equipment::query()->create([
            'name' => 'Tractor 1', 'farm_id' => $farm->id, 'tracks_hours' => true, 'current_hours' => 120, 'service_interval_hours' => 250,
            'equipment_type_id' => EquipmentType::query()->where('code', 'tractor')->value('id'),
        ]);
        $plan = FertilizationPlan::query()->create(['farm_id' => $farm->id, 'crop_id' => Crop::query()->where('code', 'mango')->value('id'), 'name' => 'Plan']);
        $task = Task::query()->create(['farm_id' => $farm->id, 'title' => 'Task']);
        $calendar = CropCalendar::query()->create(['crop_id' => Crop::query()->where('code', 'tomato')->value('id'), 'farm_id' => $farm->id, 'mode' => 'days']);
        $condition = HealthCondition::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', 'anthracnose')->firstOrFail();
        $ownCondition = HealthCondition::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', 'sigatoka')->firstOrFail()
            ->customizeFor($organization->id);
        $this->subscribe($farm, 'basic', ['agri_doctor']);
        $unit = LandUnit::query()->create(['farm_id' => $farm->id, 'type' => 'field', 'name' => 'North']);
        $cases = app(HealthCases::class);
        $case = $cases->open($farm, $owner, [
            'target' => 'area', 'land_unit_id' => $unit->id, 'severity' => 'moderate', 'description' => 'Spots',
            'symptom_ids' => [Symptom::query()->where('code', 'fruit_dark_sunken_spots')->value('id')],
        ]);
        $cases->examine($case, $owner, ['examined_on' => now()->toDateString(), 'severity' => 'severe', 'symptom_ids' => []]);
        $diagnosis = $cases->diagnose($case, $owner, $condition->id, DiagnosisConfidence::Medium);
        $cases->addLabSample($case, $owner, ['sample_type' => 'fruit', 'collected_on' => now()->toDateString(), 'diagnosis_id' => $diagnosis->id]);
        $prescriptions = app(Prescriptions::class);
        $signed = $prescriptions->draft($case, $owner);
        $signed->lines()->create(['name' => 'Pruning']);
        $prescriptions->sign($signed, $owner);
        $draft = $prescriptions->newVersion($signed, $owner);
        $mango = Crop::query()->where('code', 'mango')->firstOrFail();
        $ownMango = $mango->customizeFor($organization->id);
        $mango->update(['scientific_name' => 'Mangifera']);
        app(BlueprintUpdates::class)->announce(BlueprintKind::Crop, $mango->id);
        $link = BlueprintLink::query()->where('subject_id', $ownMango->id)->firstOrFail();
        $tests = array_map(fn (AnalysisKind $kind) => $this->labTest($farm, $owner, $kind), AnalysisKind::cases());
        $tests[] = app(SampleRequests::class)->request($farm, $owner, AnalysisKind::Soil, ['due_on' => today()->addDay()->toDateString(), 'depth_to_cm' => 30], [], $case);
        tenancy()->end();

        $urls = [
            $base,
            "{$base}/farms", "{$base}/farms/create", "{$base}/farms/{$farm->id}/edit",
            "{$base}/seasons", "{$base}/seasons/create",
            "{$base}/memberships",
            "{$base}/unit-overrides", "{$base}/unit-overrides/create",
            "{$base}/activities",
            "{$base}/crops", "{$base}/crops/create",
            "{$base}/crop-varieties", "{$base}/crop-varieties/create",
            "{$base}/rootstocks", "{$base}/rootstocks/create",
            "{$base}/warehouses", "{$base}/warehouses/create",
            "{$base}/inventory-items", "{$base}/inventory-items/create",
            "{$base}/stock-movements", "{$base}/stock-movements/create",
            "{$base}/inventory-balances",
            "{$base}/harvest-grades", "{$base}/harvest-grades/create",
            "{$base}/farm-costs", "{$base}/farm-costs/create",
            "{$base}/equipment", "{$base}/equipment/create",
            "{$base}/equipment/{$equipment->id}", "{$base}/equipment/{$equipment->id}/edit",
            "{$base}/equipment-types", "{$base}/equipment-types/create",
            "{$base}/crop-calendars", "{$base}/crop-calendars/create", "{$base}/crop-calendars/{$calendar->id}/edit",
            "{$base}/fertilization-plans", "{$base}/fertilization-plans/create", "{$base}/fertilization-plans/{$plan->id}/edit",
            "{$base}/blueprint-updates", "{$base}/blueprint-updates/{$link->id}",
            "{$base}/tasks", "{$base}/tasks/create", "{$base}/tasks/{$task->id}/edit",
            "{$base}/symptoms", "{$base}/symptoms/create",
            "{$base}/health-conditions", "{$base}/health-conditions/create", "{$base}/health-conditions/{$condition->id}",
            "{$base}/health-conditions/{$ownCondition->id}/edit",
            "{$base}/symptom-checker", "{$base}/health-reports",
            "{$base}/health-cases", "{$base}/health-cases/{$case->id}",
            "{$base}/prescriptions/{$signed->id}", "{$base}/prescriptions/{$draft->id}/edit",
            "{$base}/lab-tests", "{$base}/lab-tests/create",
            ...array_merge(...array_map(fn (LabTest $test) => ["{$base}/lab-tests/{$test->id}", "{$base}/lab-tests/{$test->id}/edit"], $tests)),
        ];

        foreach ($urls as $url) {
            $this->assertPageIsLocalized($this->actingAs($owner)->get($url), $locale, $url);
        }
        // Owners cannot edit their own membership.
        $this->actingAs($owner)->get("{$base}/memberships/{$membership->id}/edit")->assertForbidden();
    }

    #[Test]
    #[DataProvider('locales')]
    public function every_doctor_page_renders(string $locale): void
    {
        $organization = Organization::factory()->create();
        $owner = $this->memberOf($organization, Role::OrgOwner);
        $doctor = $this->memberOf($organization, Role::AgriDoctor, ['locale' => $locale]);
        $farm = $this->farmFor($organization);
        $farm->users()->attach($doctor->id, ['id' => (string) Str::uuid7()]);
        $this->subscribe($farm, 'basic', ['agri_doctor']);
        $base = "/doctor/{$organization->slug}";
        tenancy()->initialize($organization);
        $unit = LandUnit::query()->create(['farm_id' => $farm->id, 'type' => 'field', 'name' => 'North']);
        $case = app(HealthCases::class)->open($farm, $owner, ['target' => 'area', 'land_unit_id' => $unit->id, 'severity' => 'low', 'description' => 'Spots']);
        $prescriptions = app(Prescriptions::class);
        $signed = $prescriptions->draft($case, $doctor);
        $signed->lines()->create(['name' => 'Pruning']);
        $prescriptions->sign($signed, $doctor);
        $draft = $prescriptions->newVersion($signed, $doctor);
        $test = $this->labTest($farm, $doctor, AnalysisKind::Soil);
        tenancy()->end();

        $urls = [
            $base, '/doctor/profile', '/org/profile',
            "{$base}/health-cases", "{$base}/health-cases/{$case->id}",
            "{$base}/prescriptions/{$signed->id}", "{$base}/prescriptions/{$draft->id}/edit",
            "{$base}/health-conditions", "{$base}/symptoms", "{$base}/symptom-checker", "{$base}/health-reports", "{$base}/blueprint-updates",
            "{$base}/lab-tests", "{$base}/lab-tests/create", "{$base}/lab-tests/{$test->id}", "{$base}/lab-tests/{$test->id}/edit",
        ];

        foreach ($urls as $url) {
            $this->assertPageIsLocalized($this->actingAs($doctor)->get($url), $locale, $url);
        }
    }

    #[Test]
    #[DataProvider('locales')]
    public function every_engineer_page_renders(string $locale): void
    {
        $organization = Organization::factory()->create();
        $owner = $this->memberOf($organization, Role::OrgOwner);
        $doctor = $this->memberOf($organization, Role::AgriDoctor);
        $engineer = $this->memberOf($organization, Role::AgriEngineer, ['locale' => $locale]);
        $farm = $this->farmFor($organization);
        foreach ([$doctor, $engineer] as $member) {
            $farm->users()->attach($member->id, ['id' => (string) Str::uuid7()]);
        }
        $this->subscribe($farm, 'basic', ['agri_doctor', 'agri_engineer']);
        $base = "/engineer/{$organization->slug}";
        tenancy()->initialize($organization);
        $equipment = Equipment::query()->create([
            'name' => 'Tractor 1', 'farm_id' => $farm->id, 'tracks_hours' => true, 'current_hours' => 120, 'service_interval_hours' => 250,
            'equipment_type_id' => EquipmentType::query()->where('code', 'tractor')->value('id'),
        ]);
        $plan = FertilizationPlan::query()->create(['farm_id' => $farm->id, 'crop_id' => Crop::query()->where('code', 'mango')->value('id'), 'name' => 'Plan']);
        $task = Task::query()->create(['farm_id' => $farm->id, 'title' => 'Task', 'due_on' => today()]);
        $condition = HealthCondition::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', 'anthracnose')->firstOrFail();
        $unit = LandUnit::query()->create(['farm_id' => $farm->id, 'type' => 'field', 'name' => 'North']);
        $case = app(HealthCases::class)->open($farm, $owner, ['target' => 'area', 'land_unit_id' => $unit->id, 'severity' => 'low', 'description' => 'Spots']);
        $prescriptions = app(Prescriptions::class);
        $signed = $prescriptions->draft($case, $doctor);
        $signed->lines()->create(['name' => 'Pruning']);
        $prescriptions->sign($signed, $doctor);
        $test = $this->labTest($farm, $engineer, AnalysisKind::Soil);
        tenancy()->end();

        $urls = [
            $base, '/engineer/profile', "/org/{$organization->slug}",
            "{$base}/tasks", "{$base}/tasks/create", "{$base}/tasks/{$task->id}/edit",
            "{$base}/fertilization-plans", "{$base}/fertilization-plans/create", "{$base}/fertilization-plans/{$plan->id}/edit",
            "{$base}/irrigation-plans", "{$base}/irrigation-plans/create",
            "{$base}/crop-calendars", "{$base}/inventory-balances", "{$base}/inventory-items",
            "{$base}/equipment", "{$base}/equipment/{$equipment->id}",
            "{$base}/health-cases", "{$base}/health-cases/{$case->id}", "{$base}/prescriptions/{$signed->id}",
            "{$base}/health-conditions", "{$base}/health-conditions/{$condition->id}",
            "{$base}/symptoms", "{$base}/symptom-checker", "{$base}/health-reports", "{$base}/blueprint-updates",
            "{$base}/lab-tests", "{$base}/lab-tests/create", "{$base}/lab-tests/{$test->id}", "{$base}/lab-tests/{$test->id}/edit",
        ];

        foreach ($urls as $url) {
            $this->assertPageIsLocalized($this->actingAs($engineer)->get($url), $locale, $url);
        }
    }

    #[Test]
    public function only_platform_admins_can_open_the_admin_panel(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin')->assertForbidden();
    }

    #[Test]
    public function members_cannot_open_another_organizations_panel(): void
    {
        $mine = Organization::factory()->create();
        $theirs = Organization::factory()->create();
        $theirFarm = $this->farmFor($theirs);
        $owner = $this->memberOf($mine, Role::OrgOwner);

        $this->actingAs($owner)->get("/org/{$theirs->slug}/farms")->assertNotFound();
        $this->actingAs($owner)->get("/org/{$mine->slug}/farms/{$theirFarm->id}/edit")->assertNotFound();
    }

    #[Test]
    public function workers_cannot_manage_farms_in_the_panel(): void
    {
        $organization = Organization::factory()->create();
        $worker = $this->memberOf($organization, Role::Worker);

        $this->actingAs($worker)->get("/org/{$organization->slug}/farms/create")->assertForbidden();
        $this->actingAs($worker)->get("/org/{$organization->slug}/activities")->assertForbidden();
    }

    #[Test]
    #[DataProvider('locales')]
    public function a_farm_can_be_created_from_the_panel(string $locale): void
    {
        $organization = Organization::factory()->create();
        $owner = $this->memberOf($organization, Role::OrgOwner, ['locale' => $locale]);
        $this->actingAs($owner);
        app()->setLocale($locale);
        $this->enterPanel($organization);

        Livewire::test(CreateFarm::class)
            ->fillForm(['name' => 'مزرعة الوادي', 'code' => 'W-1', 'timezone' => 'Asia/Aden', 'area_m2' => 12000])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('farms', ['name' => 'مزرعة الوادي', 'organization_id' => $organization->id]);

        // Duplicate code inside the same organization is rejected with a translated message.
        Livewire::test(CreateFarm::class)
            ->fillForm(['name' => 'Other', 'code' => 'W-1', 'timezone' => 'Asia/Aden'])
            ->call('create')
            ->assertHasFormErrors(['code' => 'unique']);
    }

    #[Test]
    #[DataProvider('locales')]
    public function season_dates_are_validated_with_translated_messages(string $locale): void
    {
        $organization = Organization::factory()->create();
        $owner = $this->memberOf($organization, Role::OrgOwner, ['locale' => $locale]);
        $this->actingAs($owner);
        app()->setLocale($locale);
        $this->enterPanel($organization);

        $component = Livewire::test(CreateSeason::class)
            ->fillForm(['name' => 'Summer', 'starts_on' => '2026-06-01', 'ends_on' => '2026-05-01'])
            ->call('create')
            ->assertHasFormErrors(['ends_on' => 'after_or_equal']);

        $message = $component->errors()->first('data.ends_on');
        $locale === 'ar'
            ? $this->assertMatchesRegularExpression('/\p{Arabic}/u', $message)
            : $this->assertStringContainsString('must be a date after or equal to', $message);
    }

    /** A reviewed test with a salinity number and, for soil, what was seen in the field. */
    private function labTest(Farm $farm, User $user, AnalysisKind $kind): LabTest
    {
        $test = app(LabTests::class)->create($farm, $user, $kind, [
            'sampled_on' => today()->toDateString(), 'depth_from_cm' => 0, 'depth_to_cm' => 30, 'texture' => 'loam', 'field_check' => ['drainage' => 'slow'],
            'crop_id' => $kind === AnalysisKind::Leaf ? Crop::query()->where('code', 'mango')->value('id') : null,
        ], ['potassium' => ['value' => 2]]);
        app(LabTests::class)->review($test, $user, 'OK');

        return $test;
    }

    private function enterPanel(Organization $organization): void
    {
        Filament::setCurrentPanel(Filament::getPanel('org'));
        Filament::setTenant($organization);
        tenancy()->initialize($organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($organization->id);
    }

    private function assertPageIsLocalized(TestResponse $response, string $locale, string $url): void
    {
        $this->assertSame(200, $response->getStatusCode(), "{$url} returned {$response->getStatusCode()}");
        $html = $response->getContent();
        $dir = $locale === 'ar' ? 'rtl' : 'ltr';

        $this->assertMatchesRegularExpression("/<html[^>]*lang=\"{$locale}\"[^>]*dir=\"{$dir}\"/s", $html, "{$url}: wrong lang/dir");

        $text = $this->visibleText($html);
        $this->assertDoesNotMatchRegularExpression(
            '/\b(?:'.self::OUR_TRANSLATION_FILES.')\.[a-z_]+(?:\.[a-z_]+)*\b/',
            $text,
            "{$url}: raw translation key visible",
        );
        $this->assertStringNotContainsString('filament-', $text, "{$url}: raw Filament key visible");

        if ($locale === 'ar') {
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $text, "{$url}: no Arabic text");
        }
    }

    private function visibleText(string $html): string
    {
        $html = preg_replace('#<(script|style|template)\b[^>]*>.*?</\1>#si', ' ', $html);
        $html = preg_replace('#<[^>]+>#', ' ', $html);

        return html_entity_decode((string) $html, ENT_QUOTES | ENT_HTML5);
    }
}

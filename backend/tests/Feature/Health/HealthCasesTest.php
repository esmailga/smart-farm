<?php

namespace Tests\Feature\Health;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\Role;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Health\Enums\CaseStatus;
use App\Domains\Health\Enums\DiagnosisStatus;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\HealthCondition;
use App\Domains\Health\Models\Symptom;
use App\Domains\Health\Notifications\CaseAssigned;
use App\Domains\Health\Notifications\CaseReported;
use App\Domains\Tenancy\Models\Membership;
use App\Domains\Tenancy\Models\Organization;
use App\Domains\Tenancy\Services\Members;
use App\Filament\Org\Resources\HealthCaseResource;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ListHealthCases;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use App\Filament\Org\Resources\HealthCaseResource\RelationManagers\DiagnosesRelationManager;
use App\Filament\Org\Resources\HealthCaseResource\RelationManagers\LabSamplesRelationManager;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class HealthCasesTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $owner;

    private User $doctor;

    private User $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        Storage::fake(config('filesystems.default'));
        $this->organization = Organization::factory()->create(['default_locale' => 'en']);
        $this->farm = $this->farmFor($this->organization);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner, ['name' => 'Owner']);
        $this->doctor = $this->memberOf($this->organization, Role::AgriDoctor, ['name' => 'Doctor']);
        $this->worker = $this->memberOf($this->organization, Role::Supervisor, ['name' => 'Worker']);
        foreach ([$this->doctor, $this->worker] as $user) {
            $this->farm->users()->attach($user->id, ['id' => (string) Str::uuid7()]);
        }
        $workerMembership = Membership::query()
            ->where('organization_id', $this->organization->id)
            ->where('user_id', $this->worker->id)
            ->firstOrFail();
        app(Members::class)->savePermissions($workerMembership, [
            Permission::HealthCasesView->value => ['allowed' => false],
        ], $this->owner);
        $this->subscribe($this->farm, 'basic', ['agri_doctor']);
    }

    private function crop(string $code): string
    {
        return Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->value('id');
    }

    private function symptom(string $code): string
    {
        return Symptom::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->value('id');
    }

    private function condition(string $code): string
    {
        return HealthCondition::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->value('id');
    }

    private function plant(float $longitude = 44.2): string
    {
        return $this->actingAs($this->owner)->postJson("/farms/{$this->farm->id}/plants", [
            'longitude' => $longitude, 'latitude' => 15.35, 'crop_id' => $this->crop('mango'),
        ])->assertCreated()->json('plant.id');
    }

    private function report(User $by, array $data = []): HealthCase
    {
        $plant = $this->plant();
        $this->actingAs($by)->post("/farms/{$this->farm->id}/cases", [
            'target' => 'plants', 'plant_ids' => [$plant], 'severity' => 'moderate', ...$data,
        ])->assertRedirect()->assertSessionHasNoErrors();

        return HealthCase::query()->withoutGlobalScopes()->latest('opened_at')->latest('number')->firstOrFail();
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
    public function a_worker_reports_a_problem_with_symptoms_and_photos_from_the_phone(): void
    {
        Notification::fake();
        $engineer = $this->memberOf($this->organization, Role::AgriEngineer, [], ['membership_type' => 'consultant']);
        $this->farm->users()->attach($engineer->id, ['id' => (string) Str::uuid7()]);
        $otherEngineer = $this->memberOf($this->organization, Role::AgriEngineer); // not on this farm
        $plant = $this->plant();
        $other = $this->plant(44.2001);

        $this->actingAs($this->worker)->get("/farms/{$this->farm->id}/cases/new?".http_build_query(['plant_ids' => [$plant, $other]]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Cases/Report')->has('plants', 2)->where('crop.name', 'مانجو'));

        $response = $this->actingAs($this->worker)->post("/farms/{$this->farm->id}/cases", [
            'target' => 'plants', 'plant_ids' => [$plant, $other], 'severity' => 'severe', 'urgent' => true,
            'symptom_ids' => [$this->symptom('fruit_dark_sunken_spots')], 'description' => 'بقع سوداء على الثمار',
            'photos' => [UploadedFile::fake()->image('fruit.jpg', 800, 600)],
        ]);

        $case = HealthCase::query()->withoutGlobalScopes()->firstOrFail();
        $response->assertRedirect(route('farms.cases.show', [$this->farm, $case->id, 'reported' => 1]));
        $this->assertSame(1, $case->number);
        $this->assertSame(CaseStatus::Open, $case->status);
        $this->assertSame('urgent', $case->priority->value);
        $this->assertSame($this->crop('mango'), $case->crop_id);
        $this->assertSame(2, $case->plants()->count());
        $this->assertSame(1, $case->photos()->count());
        Storage::disk(config('filesystems.default'))->assertExists($case->photos()->first()->path);

        Notification::assertSentTo([$this->owner, $this->doctor, $engineer], CaseReported::class);
        Notification::assertNotSentTo($otherEngineer, CaseReported::class);
        Notification::assertNotSentTo($this->worker, CaseReported::class);

        $this->actingAs($this->worker)->get("/farms/{$this->farm->id}/cases/{$case->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Cases/Show')
                ->where('case.reference', '#1')->where('panel_url', null)->has('case.reported_photos', 1));
        $this->actingAs($this->worker)->get(route('farms.case-photos.show', [$this->farm, $case->photos()->first()->id]))->assertOk();
    }

    #[Test]
    public function a_report_needs_something_to_go_on_and_a_place(): void
    {
        $plant = $this->plant();
        $this->actingAs($this->worker)->post("/farms/{$this->farm->id}/cases", [
            'target' => 'plants', 'plant_ids' => [$plant], 'severity' => 'low',
        ])->assertSessionHasErrors(['symptom_ids' => __('messages.case_empty')]);

        $this->actingAs($this->worker)->post("/farms/{$this->farm->id}/cases", [
            'target' => 'area', 'severity' => 'low', 'description' => 'x',
        ])->assertSessionHasErrors('land_unit_id');

        $unit = LandUnit::query()->create(['organization_id' => $this->organization->id, 'farm_id' => $this->farm->id, 'type' => 'field', 'name' => 'North']);
        $case = $this->report($this->worker, ['target' => 'area', 'plant_ids' => [], 'land_unit_id' => $unit->id, 'description' => 'Aphids everywhere']);
        $this->assertSame($unit->id, $case->land_unit_id);
        $this->assertSame(0, $case->plants()->count());
    }

    #[Test]
    public function workers_see_only_their_own_reports_and_viewers_cannot_report(): void
    {
        $mine = $this->report($this->worker, ['description' => 'mine']);
        $theirs = $this->report($this->owner, ['description' => 'theirs']);
        $this->assertSame([1, 2], [$mine->number, $theirs->number]);

        $this->actingAs($this->worker)->get("/farms/{$this->farm->id}/cases")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('mine_only', true)->has('cases', 1)->where('cases.0.id', $mine->id));
        $this->actingAs($this->worker)->get("/farms/{$this->farm->id}/cases/{$theirs->id}")->assertForbidden();
        $this->actingAs($this->doctor)->get("/farms/{$this->farm->id}/cases")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('mine_only', false)->has('cases', 2));

        $viewer = $this->memberOf($this->organization, Role::Viewer);
        $this->farm->users()->attach($viewer->id, ['id' => (string) Str::uuid7()]);
        $this->actingAs($viewer)->get("/farms/{$this->farm->id}/cases/new")->assertForbidden();
    }

    #[Test]
    public function the_doctor_examines_diagnoses_and_confirms_with_a_lab_result(): void
    {
        $case = $this->report($this->worker, ['symptom_ids' => [$this->symptom('fruit_dark_sunken_spots')]]);
        $this->enterPanel($this->doctor);

        Livewire::test(ListHealthCases::class)->assertCanSeeTableRecords([$case]);

        $page = Livewire::test(ViewHealthCase::class, ['record' => $case->id]);
        $options = ViewHealthCase::conditionOptions($case);
        $this->assertArrayHasKey($this->condition('anthracnose'), reset($options), 'the checker suggests anthracnose first');

        $page->callAction('examine', [
            'examined_on' => now()->toDateString(), 'severity' => 'severe', 'percent_affected' => 30,
            'symptom_ids' => [$this->symptom('flower_blackening')], 'notes' => 'Wet season',
        ])->assertHasNoActionErrors();
        $case->refresh();
        $this->assertSame(CaseStatus::Diagnosing, $case->status);
        $this->assertSame('severe', $case->severity->value);
        $this->assertSame($this->doctor->id, $case->assigned_to, 'the first doctor to work on a case takes it');

        $page->callAction('diagnose', ['health_condition_id' => $this->condition('anthracnose'), 'confidence' => 'medium'])
            ->assertHasNoActionErrors();
        Livewire::test(ViewHealthCase::class, ['record' => $case->id])
            ->callAction('diagnose', ['health_condition_id' => $this->condition('anthracnose'), 'confidence' => 'high'])
            ->assertNotified(__('messages.diagnosis_exists'));
        $this->assertSame(1, $case->diagnoses()->count());
        $diagnosis = $case->diagnoses()->firstOrFail();
        $this->assertSame(DiagnosisStatus::Provisional, $diagnosis->status);

        Livewire::test(LabSamplesRelationManager::class, ['ownerRecord' => $case, 'pageClass' => ViewHealthCase::class])
            ->callTableAction('add_sample', data: [
                'sample_type' => 'fruit', 'collected_on' => now()->toDateString(), 'lab_name' => 'Central lab', 'diagnosis_id' => $diagnosis->id,
            ])->assertHasNoTableActionErrors();
        $sample = $case->labSamples()->firstOrFail();
        Livewire::test(LabSamplesRelationManager::class, ['ownerRecord' => $case, 'pageClass' => ViewHealthCase::class])
            ->callTableAction('result', $sample, data: ['result_on' => now()->toDateString(), 'result' => 'Colletotrichum isolated'])
            ->assertHasNoTableActionErrors();
        $this->assertSame('Colletotrichum isolated', $sample->refresh()->result);

        Livewire::test(DiagnosesRelationManager::class, ['ownerRecord' => $case, 'pageClass' => ViewHealthCase::class])
            ->callTableAction('confirm', $diagnosis, data: ['note' => 'Lab confirmed'])
            ->assertHasNoTableActionErrors();
        $this->assertSame(DiagnosisStatus::Confirmed, $diagnosis->refresh()->status);
        $this->assertSame($this->doctor->id, $diagnosis->decided_by);
    }

    #[Test]
    public function doctor_work_needs_the_agricultural_doctor_add_on(): void
    {
        $case = $this->report($this->worker, ['description' => 'Yellow leaves']);
        $this->farm->subscriptions()->withoutGlobalScopes()->forceDelete();
        $this->subscribe($this->farm, 'basic');
        app(Entitlements::class)->flush();

        $this->enterPanel($this->doctor);
        Livewire::test(ViewHealthCase::class, ['record' => $case->id])
            ->assertActionHidden('examine')->assertActionHidden('diagnose');

        // Basic case reporting stays in every package.
        $this->actingAs($this->worker)->get("/farms/{$this->farm->id}/cases/new")->assertOk();
    }

    #[Test]
    public function the_owner_assigns_a_doctor_and_closes_and_reopens_the_case(): void
    {
        Notification::fake();
        $case = $this->report($this->worker, ['description' => 'Wilting']);
        $this->enterPanel($this->owner);

        Livewire::test(ViewHealthCase::class, ['record' => $case->id])
            ->callAction('assign', ['assigned_to' => $this->worker->id, 'priority' => 'normal'])
            ->assertHasActionErrors(['assigned_to']);
        $page = Livewire::test(ViewHealthCase::class, ['record' => $case->id]);
        $page->callAction('assign', ['assigned_to' => $this->doctor->id, 'priority' => 'urgent'])
            ->assertHasNoActionErrors();
        $this->assertSame($this->doctor->id, $case->refresh()->assigned_to);
        Notification::assertSentTo($this->doctor, CaseAssigned::class);

        $page->callAction('close', ['outcome' => 'not_a_problem', 'closing_note' => 'Water stress only'])->assertHasNoActionErrors();
        $this->assertSame(CaseStatus::Closed, $case->refresh()->status);
        $this->assertSame($this->owner->id, $case->closed_by);

        Livewire::test(ViewHealthCase::class, ['record' => $case->id])->callAction('reopen');
        $this->assertSame(CaseStatus::Open, $case->refresh()->status);
        $this->assertNull($case->outcome);

        // Workers do not get the case list in the panel.
        $this->enterPanel($this->worker);
        $this->get(HealthCaseResource::getUrl('index', tenant: $this->organization))->assertForbidden();
    }

    #[Test]
    public function case_numbers_are_counted_per_organization(): void
    {
        $this->report($this->worker, ['description' => 'a']);
        $other = Organization::factory()->create();
        $otherFarm = $this->farmFor($other);
        $otherOwner = $this->memberOf($other, Role::OrgOwner);
        $plant = $this->actingAs($otherOwner)->postJson("/farms/{$otherFarm->id}/plants", ['longitude' => 44.2, 'latitude' => 15.35])->assertCreated()->json('plant.id');
        $this->actingAs($otherOwner)->post("/farms/{$otherFarm->id}/cases", ['target' => 'plants', 'plant_ids' => [$plant], 'severity' => 'low', 'description' => 'b'])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, HealthCase::query()->withoutGlobalScopes()->where('organization_id', $other->id)->value('number'));
        $this->actingAs($this->owner)->get("/farms/{$otherFarm->id}/cases")->assertForbidden();
    }
}

<?php

namespace Tests\Feature\Analysis;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\Role;
use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Models\MeasurementRange;
use App\Domains\Analysis\Notifications\LabTestUpdated;
use App\Domains\Analysis\Services\LabTests;
use App\Domains\Analysis\Services\SampleRequests;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Services\FieldHistory;
use App\Domains\Health\Services\HealthCases;
use App\Domains\Tasks\Enums\TaskKind;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Notifications\TaskAssigned;
use App\Domains\Tenancy\Models\Membership;
use App\Domains\Tenancy\Models\Organization;
use App\Domains\Tenancy\Services\Members;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use App\Filament\Org\Resources\LabTestResource\Pages\EditLabTest;
use App\Filament\Org\Resources\LabTestResource\Pages\ListLabTests;
use App\Filament\Org\Resources\LabTestResource\Pages\ViewLabTest;
use App\Filament\Org\Resources\TaskResource;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SampleRequestsTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private LandUnit $block;

    /** @var array<string, User> */
    private array $people = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create(['default_locale' => 'ar']);
        $this->farm = $this->farmFor($this->organization);
        $this->subscribe($this->farm, 'basic', ['agri_doctor', 'agri_engineer']);
        foreach (['owner' => Role::OrgOwner, 'engineer' => Role::AgriEngineer, 'doctor' => Role::AgriDoctor, 'supervisor' => Role::Supervisor,
            'worker' => Role::Supervisor, 'other' => Role::Supervisor] as $key => $role) {
            $this->people[$key] = $this->memberOf($this->organization, $role);
            $this->farm->users()->attach($this->people[$key]->id, ['id' => (string) Str::uuid7()]);
        }
        foreach (['worker', 'other'] as $collector) {
            $membership = Membership::query()
                ->where('organization_id', $this->organization->id)
                ->where('user_id', $this->people[$collector]->id)
                ->firstOrFail();
            app(Members::class)->savePermissions($membership, [
                Permission::LabTestsView->value => ['allowed' => false],
                Permission::TasksManage->value => ['allowed' => false],
            ], $this->people['owner']);
        }
        tenancy()->initialize($this->organization);
        $this->block = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'قطعة أ']);
        tenancy()->end();
    }

    private function enterPanel(string $who, string $locale = 'ar', string $panel = 'org'): void
    {
        $this->people[$who]->update(['locale' => $locale]);
        $this->actingAs($this->people[$who]->fresh());
        app()->setLocale($locale);
        Filament::setCurrentPanel(Filament::getPanel($panel));
        Filament::setTenant($this->organization);
        tenancy()->initialize($this->organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);
    }

    private function mango(): string
    {
        return Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', 'mango')->firstOrFail()->id;
    }

    private function request(string $by = 'engineer', array $samplers = ['worker'], array $data = [], AnalysisKind $kind = AnalysisKind::Soil, ?HealthCase $case = null): LabTest
    {
        tenancy()->initialize($this->organization);

        return app(SampleRequests::class)->request($this->farm, $this->people[$by], $kind,
            ['land_unit_id' => $this->block->id, 'crop_id' => $this->mango(), 'depth_from_cm' => 0, 'depth_to_cm' => 30, 'spots' => 15, ...$data],
            array_map(fn (string $who) => $this->people[$who]->id, $samplers), $case)->refresh();
    }

    private function healthCase(): HealthCase
    {
        tenancy()->initialize($this->organization);
        $case = app(HealthCases::class)->open($this->farm, $this->people['worker'], ['target' => 'area', 'land_unit_id' => $this->block->id, 'severity' => 'moderate', 'description' => 'اصفرار']);
        $case->update(['assigned_to' => $this->people['doctor']->id, 'crop_id' => $this->mango()]);

        return $case->refresh();
    }

    private function sampleUrl(LabTest $test): string
    {
        return "/farms/{$this->farm->id}/samples/{$test->id}";
    }

    /** @return list<string> who was told about the event */
    private function told(string $event): array
    {
        return collect($this->people)->filter(fn (User $u) => Notification::sent($u, LabTestUpdated::class, fn (LabTestUpdated $n) => $n->event === $event)->isNotEmpty())
            ->keys()->sort()->values()->all();
    }

    #[Test]
    #[DataProvider('locales')]
    public function an_engineer_requests_a_test_and_a_worker_takes_the_sample(string $locale): void
    {
        $this->enterPanel('engineer', $locale);
        Livewire::test(ListLabTests::class)->callAction('request_test', [
            'kind' => 'soil', 'farm_id' => $this->farm->id, 'land_unit_id' => $this->block->id, 'crop_id' => $this->mango(),
            'depth_from_cm' => 0, 'depth_to_cm' => 30, 'spots' => 15, 'due_on' => today()->addWeek()->toDateString(),
            'request_note' => 'الملوحة', 'assignee_ids' => [$this->people['worker']->id],
        ])->assertHasNoActionErrors();

        $test = LabTest::query()->firstOrFail();
        $task = Task::query()->where('lab_test_id', $test->id)->with('assignees')->firstOrFail();
        $this->assertSame('requested', $test->state());
        $this->assertNull($test->sampled_by);
        $this->assertSame(TaskKind::Sampling, $task->kind);
        $this->assertSame([$this->people['worker']->id], $task->assignees->pluck('user_id')->all());
        // Kept in the organization's language, with the steps for trees.
        $this->assertSame(__('messages.task_sample_title.soil', ['place' => 'قطعة أ'], 'ar'), $task->getRawOriginal('title'));
        $this->assertStringContainsString(__('messages.sample_steps.soil_trees', [], 'ar'), $task->getRawOriginal('description'));
        $this->assertStringContainsString('الملوحة', $task->getRawOriginal('description'));
        Livewire::test(ViewLabTest::class, ['record' => $test->id])->assertOk()->assertSee(__('enums.lab_test_state.requested'))
            ->assertActionVisible('sampling_page')->assertActionHidden('review');
        tenancy()->end();

        $worker = $this->people['worker'];
        $worker->update(['locale' => $locale]);
        $this->actingAs($worker->fresh())->get($this->sampleUrl($test))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Samples/Show')->where('can_record', true)->where('sample.spots', 15)->has('checks', 6)->where('urls.test', null)
            ->where('sample.instructions', fn (string $text) => str_contains($text, __('messages.sample_steps.soil_trees', [], $locale))));
        // The task can't be ticked off without recording the sample.
        $this->postJson("/farms/{$this->farm->id}/tasks/{$task->id}/complete")->assertJsonValidationErrors('task');

        $this->post($this->sampleUrl($test), ['sampled_on' => now($this->farm->timezone)->toDateString(), 'depth_from_cm' => 0, 'depth_to_cm' => 30, 'spots' => 2,
            'field_check' => ['drainage' => 'slow', 'crust' => ''], 'points' => [['lng' => 44.2, 'lat' => 15.35], ['lng' => 44.21, 'lat' => 15.36]]])
            ->assertSessionHasNoErrors()->assertRedirect($this->sampleUrl($test));

        $test->refresh();
        $this->assertSame('awaiting_results', $test->state());
        $this->assertSame($worker->id, $test->sampled_by);
        $this->assertSame(['drainage' => 'slow'], $test->field_check);
        $this->assertSame(44.21, $test->points[1]['lng']);
        $this->assertSame(TaskStatus::Done, $task->refresh()->status);
        // A sample is taken once.
        $this->post($this->sampleUrl($test), ['sampled_on' => today()->toDateString()])->assertForbidden();
    }

    #[Test]
    public function a_worker_opens_only_the_samples_they_were_given(): void
    {
        $test = $this->request();
        $elsewhere = $this->farmFor($this->organization);
        tenancy()->end();

        $this->actingAs($this->people['other'])->get($this->sampleUrl($test))->assertForbidden();
        $this->actingAs($this->people['other'])->post($this->sampleUrl($test), ['sampled_on' => today()->toDateString()])->assertForbidden();
        $this->actingAs($this->people['supervisor'])->get($this->sampleUrl($test))->assertOk();
        $this->actingAs($this->people['owner'])->get("/farms/{$elsewhere->id}/samples/{$test->id}")->assertNotFound();
        $stranger = $this->memberOf(Organization::factory()->create(), Role::OrgOwner);
        $this->assertContains($this->actingAs($stranger)->get($this->sampleUrl($test))->getStatusCode(), [403, 404]);
        $this->assertSame('requested', $test->refresh()->state());
    }

    #[Test]
    #[DataProvider('locales')]
    public function a_bad_sample_is_refused(string $locale): void
    {
        $test = $this->request();
        tenancy()->end();
        $this->people['worker']->update(['locale' => $locale]);

        $this->actingAs($this->people['worker']->fresh())->post($this->sampleUrl($test), [
            'sampled_on' => now($this->farm->timezone)->addDays(2)->toDateString(), 'depth_from_cm' => 30, 'depth_to_cm' => 10,
        ])->assertSessionHasErrors(['sampled_on' => __('messages.lab_test_date_in_future', [], $locale), 'depth_to_cm']);
        $this->post($this->sampleUrl($test), ['sampled_on' => today()->toDateString(), 'points' => [['lng' => 500, 'lat' => 1]]])->assertSessionHasErrors('points.0.lng');
        $this->assertSame('requested', $test->refresh()->state());
    }

    #[Test]
    #[DataProvider('locales')]
    public function a_doctor_requests_a_test_from_a_case_and_hears_about_each_step(string $locale): void
    {
        $case = $this->healthCase();
        Notification::fake();
        $this->enterPanel('doctor', $locale, 'doctor');
        Livewire::test(ViewHealthCase::class, ['record' => $case->id])
            ->mountAction('request_test')->assertActionDataSet(['land_unit_id' => $this->block->id, 'crop_id' => $this->mango()])
            ->setActionData(['assignee_ids' => [$this->people['worker']->id]])->callMountedAction()->assertHasNoActionErrors();

        $test = LabTest::query()->firstOrFail();
        $this->assertSame($case->id, $test->health_case_id);
        Notification::assertSentTo($this->people['worker'], TaskAssigned::class);
        $this->assertSame([], $this->told('requested'));

        app(SampleRequests::class)->record($test, $this->people['worker'], ['sampled_on' => today()->toDateString()]);
        $this->assertSame(['doctor'], $this->told('sampled'));
        app(LabTests::class)->update($test, [], ['ph' => ['value' => 8.4]], $this->people['engineer']);
        $this->assertSame(['doctor'], $this->told('results'));
        // A corrected number is not a new result.
        app(LabTests::class)->update($test, [], ['ph' => ['value' => 8.3]], $this->people['supervisor']);
        $this->assertSame(['doctor'], $this->told('results'));
        app(LabTests::class)->review($test->refresh(), $this->people['engineer'], 'x');
        $this->assertSame(['doctor'], $this->told('advice'));
    }

    #[Test]
    #[DataProvider('locales')]
    public function without_a_sampler_the_people_who_assign_tasks_are_told(string $locale): void
    {
        foreach ($this->people as $user) {
            $user->update(['locale' => $locale]);
        }
        $test = $this->request('doctor', []);

        $notes = $this->people['supervisor']->notifications()->get();
        $this->assertCount(1, $notes);
        $this->assertSame(__('notifications.lab_test.requested', ['kind' => __('enums.analysis_kind.soil', [], $locale), 'place' => 'قطعة أ'], $locale), $notes[0]->data['title']);
        $this->assertStringContainsString("/org/{$this->organization->slug}/lab-tests/{$test->id}", $notes[0]->data['actions'][0]['url']);
        $this->assertStringContainsString("/engineer/{$this->organization->slug}/lab-tests/{$test->id}", $this->people['engineer']->notifications()->firstOrFail()->data['actions'][0]['url']);
        $this->assertSame(0, $this->people['worker']->notifications()->count());
        $this->assertSame(0, $this->people['doctor']->notifications()->count());
    }

    #[Test]
    public function a_request_can_be_changed_before_the_sample_is_taken(): void
    {
        $test = $this->request('doctor');
        $this->enterPanel('engineer');
        Livewire::test(EditLabTest::class, ['record' => $test->id])
            ->fillForm(['lab_name' => 'Sanaa lab'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('Sanaa lab', $test->refresh()->lab_name);
        $this->assertSame('requested', $test->state());

        // Results without the day of the sample make no sense.
        Livewire::test(EditLabTest::class, ['record' => $test->id])
            ->fillForm(['results' => ['soil' => ['ph' => ['value' => '7']]]])->call('save')->assertHasFormErrors(['sampled_on' => 'required']);
        $this->assertSame('requested', $test->refresh()->state());
    }

    #[Test]
    public function entering_the_date_and_results_in_the_panel_finishes_the_task_with_one_message(): void
    {
        $test = $this->request('doctor');
        Notification::fake();
        $this->enterPanel('engineer');
        Livewire::test(EditLabTest::class, ['record' => $test->id])
            ->fillForm(['sampled_on' => today()->toDateString(), 'results' => ['soil' => ['ph' => ['value' => '7']]]])
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame('to_review', $test->refresh()->state());
        $this->assertSame($this->people['engineer']->id, $test->sampled_by);
        $this->assertSame(TaskStatus::Done, Task::query()->where('lab_test_id', $test->id)->firstOrFail()->status);
        $this->assertSame([], $this->told('sampled'));
        $this->assertSame(['doctor'], $this->told('results'));
    }

    #[Test]
    #[DataProvider('locales')]
    public function cancelling_the_request_cancels_the_task(string $locale): void
    {
        $test = $this->request();
        $this->enterPanel('engineer', $locale);
        Livewire::test(ViewLabTest::class, ['record' => $test->id])->callAction('delete');

        $this->assertSoftDeleted($test);
        $this->assertSame(TaskStatus::Cancelled, Task::query()->where('lab_test_id', $test->id)->firstOrFail()->status);
    }

    #[Test]
    public function only_people_who_can_take_samples_are_sent(): void
    {
        $viewer = $this->memberOf($this->organization, Role::Viewer);
        tenancy()->initialize($this->organization);
        $this->assertNotContains($viewer->id, app(SampleRequests::class)->samplers($this->farm)->pluck('id'));

        $this->people['viewer'] = $viewer;
        $this->expectException(ValidationException::class);
        $this->request('engineer', ['viewer']);
    }

    #[Test]
    public function the_doctor_and_engineer_panels_offer_the_farms_workers(): void
    {
        foreach (['doctor', 'engineer'] as $panel) {
            $this->enterPanel($panel, 'ar', $panel);
            $this->assertArrayHasKey($this->people['worker']->id, TaskResource::workers($this->farm->id), $panel);
            // The panel itself still opens only for its own role.
            $this->assertFalse($this->people['worker']->canAccessPanel(Filament::getPanel($panel)));
        }
    }

    #[Test]
    public function supervisors_and_workers_cannot_request_tests(): void
    {
        $case = $this->healthCase();
        $this->enterPanel('supervisor');
        Livewire::test(ListLabTests::class)->assertActionHidden('request_test');
        $this->assertFalse($this->people['supervisor']->can('enterOnFarm', [LabTest::class, $this->farm]));
        $this->assertFalse($this->people['worker']->can('enterOnFarm', [LabTest::class, $this->farm]));
        $this->assertSame(0, LabTest::query()->where('health_case_id', $case->id)->count());
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_field_history_shows_tests_of_the_area_with_numbers_out_of_range_first(string $locale): void
    {
        MeasurementRange::query()->create(['kind' => 'soil', 'measurement' => 'salinity', 'high_above' => 2]);
        $case = $this->healthCase();
        $other = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'قطعة ب']);
        $tests = app(LabTests::class);
        $make = fn (AnalysisKind $kind, array $data, array $results) => $tests->create($this->farm, $this->people['engineer'], $kind, ['sampled_on' => today()->subMonth()->toDateString(), ...$data], $results);
        $make(AnalysisKind::Soil, ['land_unit_id' => $this->block->id], ['ph' => ['value' => 7], 'salinity' => ['value' => 4.5]]);
        $make(AnalysisKind::Soil, ['land_unit_id' => $other->id], ['ph' => ['value' => 7]]);
        $make(AnalysisKind::Soil, ['land_unit_id' => $this->block->id, 'sampled_on' => today()->subYears(2)->toDateString()], ['ph' => ['value' => 7]]);
        $make(AnalysisKind::Water, [], ['salinity' => ['value' => 1]]);
        $this->request('doctor', ['worker'], [], AnalysisKind::Soil, $case);
        $this->request('doctor', ['worker']); // asked for outside the case: not part of its history yet
        $this->enterPanel('doctor', $locale);

        $history = app(FieldHistory::class)->forCase($case);
        $this->assertSame(3, $history['tests']['count']);
        $soil = collect($history['tests']['entries'])->firstWhere('warning', true);
        $this->assertSame(__('enums.measurement.salinity').': 4.5 '.__('enums.test_unit.ds_m').' ('.__('enums.test_level.high').')', $soil['details'][1]);
        $this->assertContains(__('enums.lab_test_state.requested'), collect($history['tests']['entries'])->flatMap(fn ($e) => $e['details'])->all());
        $this->assertContains('tests', app(FieldHistory::class)->categoriesFor($case, $history));
        Livewire::test(ViewHealthCase::class, ['record' => $case->id])->assertOk()->assertSee(__('history.categories.tests'));

        $this->enterPanel('worker', $locale);
        $this->assertNotContains('tests', app(FieldHistory::class)->categoriesFor($case, $history));
    }
}

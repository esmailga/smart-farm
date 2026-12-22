<?php

namespace App\Domains\Analysis\Services;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\Role;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Notifications\LabTestUpdated;
use App\Domains\Catalogue\Enums\CropCategory;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Farms\Models\Farm;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Irrigation\Services\IrrigationSchedule;
use App\Domains\Tasks\Enums\TaskKind;
use App\Domains\Tasks\Enums\TaskSource;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Services\TaskBoard;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Traits\Localizable;
use Illuminate\Validation\ValidationException;

/**
 * How engineers, doctors and workers share a test: someone asks for it (alone or from a
 * health case), a worker takes the sample as a task, and the people waiting for it hear
 * when the sample is taken, the results arrive and the advice is written.
 */
class SampleRequests
{
    use Localizable;

    public function __construct(
        private readonly LabTests $tests,
        private readonly TaskBoard $tasks,
        private readonly AccessManager $access,
        private readonly IrrigationSchedule $areas,
    ) {}

    /**
     * Asks for a test and creates the task of taking its sample.
     *
     * @param  array<string, mixed>  $data  the sample's fields known so far, plus due_on and request_note
     * @param  list<string>  $samplerIds  who takes it; empty: someone who assigns tasks decides
     */
    public function request(Farm $farm, User $by, AnalysisKind $kind, array $data, array $samplerIds = [], ?HealthCase $case = null): LabTest
    {
        if ($case !== null && $case->farm_id !== $farm->id) {
            throw ValidationException::withMessages(['health_case_id' => __('messages.lab_test_case_not_on_farm')]);
        }
        $allowed = $this->samplers($farm)->pluck('id')->all();
        if (array_diff($samplerIds, $allowed) !== []) {
            throw ValidationException::withMessages(['assignee_ids' => __('messages.lab_test_sampler_not_allowed')]);
        }

        return DB::transaction(function () use ($farm, $by, $kind, $data, $samplerIds, $case): LabTest {
            $test = $this->tests->create($farm, $by, $kind, [...$data, 'sampled_on' => null]);
            $test->update([
                'sampled_by' => null, 'requested_by' => $by->id, 'requested_at' => now(), 'health_case_id' => $case?->id,
                'due_on' => $data['due_on'] ?? null, 'request_note' => $data['request_note'] ?? null,
            ]);
            $test->load(['landUnit', 'source']);

            // Written in the organization's language, since the task is shared by its members.
            $locale = (string) (Organization::query()->find($farm->organization_id)?->default_locale ?: config('app.locale'));
            $this->withLocale($locale, fn () => $this->tasks->create($farm, $farm->organization_id, [
                'title' => __("messages.task_sample_title.{$kind->value}", ['place' => $test->place()]),
                'description' => $this->instructions($test),
                'kind' => TaskKind::Sampling,
                'land_unit_id' => $test->land_unit_id,
                'due_on' => $data['due_on'] ?? null,
                'health_case_id' => $case?->id,
                'lab_test_id' => $test->id,
            ], $samplerIds, $by, TaskSource::LabTest));

            if ($samplerIds === []) {
                $this->tell($test, 'requested', $by, $this->members($farm, Permission::TasksManage));
            }

            return $test;
        });
    }

    /**
     * Records that the sample was taken: when, where and what was seen.
     *
     * @param  array<string, mixed>  $data
     */
    public function record(LabTest $test, User $by, array $data): void
    {
        if ($test->sampled_on !== null) {
            throw ValidationException::withMessages(['sampled_on' => __('messages.lab_test_already_sampled')]);
        }
        if (empty($data['sampled_on'])) {
            throw ValidationException::withMessages(['sampled_on' => __('validation.required', ['attribute' => __('fields.sampled_on')])]);
        }
        $this->tests->update($test, $data, null, $by);
    }

    /** Finishes the sampling task and tells whoever asked. Called when a sample date is first set. */
    public function taken(LabTest $test, ?User $by, bool $tell = true): void
    {
        foreach ($this->openTasks($test) as $task) {
            $assignees = $task->assignees()->get();
            if ($by !== null && ($assignees->isEmpty() || $assignees->contains('user_id', $by->id))) {
                $this->tasks->complete($task, $by);
            }
            // One sample is enough: nobody else has to take it again.
            $task->assignees()->whereNull('completed_at')->update(['completed_at' => now()]);
            $this->tasks->refreshStatus($task);
        }
        if ($tell) {
            $this->tell($test, 'sampled', $by, $this->waiting($test));
        }
    }

    /** The first numbers arrived: the people who review tests, whoever asked and the case's doctor. */
    public function resultsArrived(LabTest $test, ?User $by): void
    {
        $this->tell($test, 'results', $by, $this->reviewers($this->farm($test))->concat($this->waiting($test)));
    }

    public function reviewed(LabTest $test, User $by): void
    {
        $this->tell($test, 'advice', $by, $this->waiting($test));
    }

    /** A test that is no longer wanted: its sampling task is cancelled with it. */
    public function cancelTasks(LabTest $test): void
    {
        $this->openTasks($test)->each(fn (Task $task) => $task->update(['status' => TaskStatus::Cancelled]));
    }

    /**
     * People who can be sent to take a sample on this farm.
     *
     * @return Collection<int, User>
     */
    public function samplers(Farm $farm): Collection
    {
        return $this->tasks->workers($farm)->filter(fn (User $user) => $this->access->canOnFarm($user, $farm, Permission::LabTestsCollect)
            || $this->access->canOnFarm($user, $farm, Permission::LabTestsManage))->values();
    }

    /** The latest sample of this kind taken from the area, an area above it or the whole farm. */
    public function latest(Farm $farm, AnalysisKind $kind, ?string $unitId): ?LabTest
    {
        return LabTest::query()->where('farm_id', $farm->id)->where('kind', $kind)->whereNotNull('sampled_on')
            ->when($kind !== AnalysisKind::Water, fn ($q) => $q->where(fn ($q) => $q->whereNull('land_unit_id')
                ->when($unitId, fn ($q) => $q->orWhereIn('land_unit_id', $this->areas->path([$unitId])))))
            ->with(['results', 'landUnit', 'source'])->orderByDesc('sampled_on')->orderByDesc('created_at')->first();
    }

    /** The steps a worker follows, in the current language, with the depth and the note of whoever asked. */
    public function instructions(LabTest $test): string
    {
        $category = $test->crop_id ? Crop::query()->withoutGlobalScopes()->find($test->crop_id)?->category : null;
        $steps = match (true) {
            $test->kind !== AnalysisKind::Soil => $test->kind->value,
            in_array($category, [CropCategory::Fruit, CropCategory::CashCrop], true) => 'soil_trees',
            default => 'soil',
        };

        return collect([
            $test->request_note,
            $test->depth_to_cm !== null ? __('fields.depth').': '.__('fields.depth_range', ['from' => $test->depth_from_cm ?? 0, 'to' => $test->depth_to_cm]) : null,
            $test->spots !== null ? __('fields.spots').': '.$test->spots : null,
            __("messages.sample_steps.{$steps}"),
        ])->filter()->implode("\n");
    }

    /**
     * Whoever asked for or recorded the test, and the doctor of its health case.
     *
     * @return Collection<int, User>
     */
    private function waiting(LabTest $test): Collection
    {
        $doctor = $test->health_case_id ? HealthCase::query()->withoutGlobalScopes()->whereKey($test->health_case_id)->value('assigned_to') : null;

        return User::query()->whereIn('id', array_filter([$test->requested_by, $test->created_by, $doctor]))->where('is_active', true)->get();
    }

    /**
     * Engineers and doctors who review tests on the farm; the owner only when there is nobody else.
     *
     * @return Collection<int, User>
     */
    private function reviewers(Farm $farm): Collection
    {
        /** @var Organization $organization */
        $organization = Organization::query()->findOrFail($farm->organization_id);
        [$owners, $staff] = $this->members($farm, Permission::LabTestsReview)->partition(
            fn (User $user) => $this->access->inOrganization($organization, fn () => $user->hasRole(Role::OrgOwner->value), $user));

        return $staff->isNotEmpty() ? $staff : $owners;
    }

    /** @return Collection<int, User> */
    private function members(Farm $farm, Permission $permission): Collection
    {
        /** @var Organization $organization */
        $organization = Organization::query()->findOrFail($farm->organization_id);

        return $organization->users()->where('users.is_active', true)->get()
            ->filter(fn (User $user) => $this->access->canOnFarm($user, $farm, $permission))->values();
    }

    /** @param Collection<int, User> $people */
    private function tell(LabTest $test, string $event, ?User $by, Collection $people): void
    {
        $farm = $this->farm($test);
        $people = $people->unique('id')->reject(fn (User $user) => $user->id === $by?->id)
            ->filter(fn (User $user) => $this->access->canOnFarm($user, $farm, Permission::LabTestsView));
        if ($people->isNotEmpty()) {
            Notification::send($people, new LabTestUpdated($test->id, $event));
        }
    }

    /** @return Collection<int, Task> */
    private function openTasks(LabTest $test): Collection
    {
        return Task::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('lab_test_id', $test->id)->where('status', TaskStatus::Open)->get();
    }

    private function farm(LabTest $test): Farm
    {
        return Farm::query()->withoutGlobalScopes()->findOrFail($test->farm_id);
    }
}

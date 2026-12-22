<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Fertilization\Models\FertilizerApplication;
use App\Domains\Health\Models\PrescriptionApplication;
use App\Domains\Health\Services\SafetyIntervals;
use App\Domains\Tasks\Enums\TaskKind;
use App\Domains\Tasks\Enums\TaskSource;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Models\TaskAssignee;
use App\Domains\Tasks\Services\TaskBoard;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Tasks on the farm map: workers see and finish theirs; managers create and assign. */
class TaskController extends Controller
{
    public function store(Request $request, Farm $farm, TaskBoard $board): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $manages = Gate::allows('manageFarm', [Task::class, $farm]);
        abort_unless($manages || Gate::allows('createOwn', [Task::class, $farm]), 403);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'kind' => ['nullable', Rule::enum(TaskKind::class)->only([TaskKind::General, TaskKind::Fertilizer, TaskKind::Maintenance, TaskKind::Irrigation, TaskKind::Desuckering])],
            'repeat_every_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'land_unit_id' => ['nullable', 'uuid'],
            'due_on' => ['nullable', 'date_format:Y-m-d'],
            'assignees' => ['nullable', 'array', 'max:200'],
            'assignees.*' => ['uuid'],
        ]);

        $task = $manages
            ? $board->create($farm, $farm->organization_id, $data, $data['assignees'] ?? [], $user)
            : $board->create($farm, $farm->organization_id, [...$data, 'kind' => TaskKind::General, 'repeat_every_days' => null], [$user->id], $user, TaskSource::Worker);

        return response()->json(['tasks' => self::forMap($farm, $user)], 201);
    }

    public function complete(Request $request, Farm $farm, Task $task, TaskBoard $board): JsonResponse
    {
        abort_unless($task->farm_id === $farm->id, 404);
        Gate::authorize('complete', $task);
        // A treatment is finished by recording what was applied (stock, PHI and REI follow from it).
        if ($task->kind === TaskKind::Treatment) {
            throw ValidationException::withMessages(['task' => __('messages.treatment_needs_record')]);
        }
        // A sample is finished by recording when and where it was taken.
        if ($task->kind === TaskKind::Sampling && $task->lab_test_id !== null) {
            throw ValidationException::withMessages(['task' => __('messages.sample_needs_record')]);
        }
        $data = $request->validate(['fertilizer_application_id' => ['nullable', 'uuid']]);
        $application = ! empty($data['fertilizer_application_id'])
            ? FertilizerApplication::query()->where('farm_id', $farm->id)->where('created_by', $request->user()->id)->find($data['fertilizer_application_id'])
            : null;

        $board->complete($task, $request->user(), $application);

        return response()->json(['tasks' => self::forMap($farm, $request->user())]);
    }

    public function destroy(Request $request, Farm $farm, Task $task): JsonResponse
    {
        abort_unless($task->farm_id === $farm->id, 404);
        Gate::authorize('delete', $task);
        $task->delete();

        return response()->json(['tasks' => self::forMap($farm, $request->user())]);
    }

    /**
     * Open tasks for the map: all of the farm's for those who manage tasks, otherwise the
     * person's own. Tasks finished in the last 7 days are included so people see their progress.
     *
     * @return list<array<string, mixed>>
     */
    public static function forMap(Farm $farm, User $user): array
    {
        if (! Gate::forUser($user)->allows('viewFarm', [Task::class, $farm])) {
            return [];
        }
        $manages = Gate::forUser($user)->allows('manageFarm', [Task::class, $farm]);
        $tasks = Task::query()->where('farm_id', $farm->id)
            ->where(fn ($q) => $q->where('status', TaskStatus::Open)->orWhere('completed_at', '>=', now()->subDays(7)))
            ->when(! $manages, fn ($q) => $q->whereHas('assignees', fn ($a) => $a->where('user_id', $user->id)))
            ->with(['assignees.user', 'landUnit', 'planLine'])
            ->orderByRaw("status = 'open' DESC")->orderByRaw('due_on IS NULL')->orderBy('due_on')->orderByDesc('created_at')
            ->limit(200)->get();
        $applications = PrescriptionApplication::query()->whereIn('task_id', $tasks->where('kind', TaskKind::Treatment)->pluck('id'))
            ->pluck('id', 'task_id');
        $noEntry = self::noEntryByUnit($farm, $tasks->pluck('land_unit_id')->filter()->unique()->values()->all());

        return $tasks->map(function (Task $task) use ($user, $farm, $applications, $noEntry) {
            $mine = $task->assignees->firstWhere('user_id', $user->id);

            return [
                'id' => $task->id,
                'title' => $task->title,
                'description' => $task->description,
                'kind' => $task->kind->value,
                'kind_label' => $task->kind->getLabel(),
                'status' => $task->status->value,
                'due_on' => $task->due_on?->toDateString(),
                'overdue' => $task->isOverdue(),
                'land_unit_id' => $task->land_unit_id,
                'land_unit' => $task->landUnit?->name,
                'plan_line_id' => $task->fertilization_plan_line_id,
                'assignees' => $task->assignees->map(fn (TaskAssignee $a) => ['name' => $a->user?->name, 'done' => $a->completed_at !== null])->values()->all(),
                'my_part' => $mine ? ($mine->completed_at ? 'done' : 'open') : null,
                'can_complete' => Gate::forUser($user)->allows('complete', $task),
                'can_delete' => Gate::forUser($user)->allows('delete', $task),
                'action_url' => match (true) {
                    $applications->has($task->id) => route('farms.treatments.show', [$farm, $applications[$task->id]]),
                    $task->kind === TaskKind::FollowUp && $task->health_case_id !== null => route('farms.cases.show', [$farm, $task->health_case_id]),
                    $task->kind === TaskKind::Sampling && $task->lab_test_id !== null => route('farms.samples.show', [$farm, $task->lab_test_id]),
                    default => null,
                },
                'no_entry' => $task->status === TaskStatus::Open && $task->land_unit_id ? ($noEntry[$task->land_unit_id] ?? null) : null,
            ];
        })->values()->all();
    }

    /**
     * "No entry until …" for each area with a running re-entry interval.
     *
     * @param  list<string>  $unitIds
     * @return array<string, string>
     */
    private static function noEntryByUnit(Farm $farm, array $unitIds): array
    {
        $safety = app(SafetyIntervals::class);
        if ($unitIds === [] || $safety->noEntryOnFarm($farm) === []) {
            return [];
        }
        $timezone = $farm->timezone ?: (string) config('app.timezone');
        $result = [];
        foreach (LandUnit::query()->whereIn('id', $unitIds)->get() as $unit) {
            $restriction = $safety->noEntry($farm, [], $unit)->first();
            if ($restriction) {
                $result[$unit->id] = $safety->noEntryText($restriction, $timezone);
            }
        }

        return $result;
    }
}

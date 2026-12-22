<?php

namespace App\Domains\Tasks\Services;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Calendar\Services\CropCalendars;
use App\Domains\Equipment\Models\Equipment;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Models\Season;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Fertilization\Models\FertilizationPlanLine;
use App\Domains\Fertilization\Models\FertilizerApplication;
use App\Domains\Irrigation\Models\IrrigationPlan;
use App\Domains\Irrigation\Services\IrrigationSchedule;
use App\Domains\Tasks\Enums\TaskKind;
use App\Domains\Tasks\Enums\TaskSource;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Models\TaskAssignee;
use App\Domains\Tasks\Notifications\TaskAssigned;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Localizable;
use Illuminate\Validation\ValidationException;

/**
 * Creates tasks (by hand, by workers for themselves, from fertilization and irrigation plans
 * and from equipment service reminders), assigns workers and records each worker's part as done.
 */
class TaskBoard
{
    use Localizable;

    public function __construct(
        private readonly AccessManager $access,
        private readonly CropCalendars $calendars,
    ) {}

    /** People who can be given tasks on a farm: members with tasks.execute and access to it. */
    public function workers(Farm $farm): Collection
    {
        /** @var Organization $organization */
        $organization = Organization::query()->findOrFail($farm->organization_id);

        return $organization->users()->where('users.is_active', true)->orderBy('users.name')->get()
            ->filter(fn (User $user) => $this->access->canOnFarm($user, $farm, Permission::TasksExecute))
            ->values();
    }

    /**
     * Whether a worker may create tasks for themselves on this farm. When the farm's switch is
     * on, every worker can and the per-worker setting doesn't apply; when it is off, only the
     * workers switched on one by one can.
     */
    public function canCreateOwn(User $user, Farm $farm): bool
    {
        if ($farm->workers_create_tasks) {
            return true;
        }

        return (bool) DB::table('farm_user')->where('farm_id', $farm->id)->where('user_id', $user->id)->value('can_create_tasks');
    }

    public function setWorkerSwitch(Farm $farm, string $userId, ?bool $allowed): void
    {
        DB::table('farm_user')->updateOrInsert(
            ['farm_id' => $farm->id, 'user_id' => $userId],
            ['can_create_tasks' => $allowed, 'updated_at' => now()] + (DB::table('farm_user')->where('farm_id', $farm->id)->where('user_id', $userId)->exists()
                ? [] : ['id' => (string) Str::uuid7(), 'created_at' => now()]),
        );
    }

    /**
     * @param array{
     *     title: string, description?: string|null, kind?: string|TaskKind|null, land_unit_id?: string|null, due_on?: string|null,
     *     fertilization_plan_line_id?: string|null, equipment_id?: string|null
     * } $data
     * @param  list<string>  $assigneeIds
     */
    public function create(?Farm $farm, string $organizationId, array $data, array $assigneeIds, ?User $creator, TaskSource $source = TaskSource::Manual, ?string $sourceKey = null): Task
    {
        if ($farm !== null && ! empty($data['land_unit_id'])
            && ! LandUnit::query()->withoutGlobalScopes()->where('farm_id', $farm->id)->whereKey($data['land_unit_id'])->exists()) {
            throw ValidationException::withMessages(['land_unit_id' => __('messages.fertilizer_area_not_on_farm')]);
        }
        $assigneeIds = array_values(array_unique($assigneeIds));
        if ($assigneeIds !== []) {
            $allowed = $farm ? $this->workers($farm)->pluck('id')->all() : [];
            foreach ($assigneeIds as $i => $id) {
                if (! in_array($id, $allowed, true)) {
                    throw ValidationException::withMessages(["assignees.{$i}" => __('messages.task_worker_not_on_farm')]);
                }
            }
        }

        $task = DB::transaction(function () use ($farm, $organizationId, $data, $assigneeIds, $creator, $source, $sourceKey): Task {
            $task = Task::query()->create([
                'organization_id' => $organizationId,
                'farm_id' => $farm?->id,
                'land_unit_id' => $data['land_unit_id'] ?? null,
                'kind' => $data['kind'] ?? TaskKind::General,
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'due_on' => $data['due_on'] ?? null,
                'repeat_every_days' => $data['repeat_every_days'] ?? null,
                'source' => $source,
                'fertilization_plan_line_id' => $data['fertilization_plan_line_id'] ?? null,
                'equipment_id' => $data['equipment_id'] ?? null,
                'health_case_id' => $data['health_case_id'] ?? null,
                'lab_test_id' => $data['lab_test_id'] ?? null,
                'source_key' => $sourceKey,
                'created_by' => $creator?->id,
            ]);
            foreach ($assigneeIds as $id) {
                $task->assignees()->create(['user_id' => $id]);
            }

            return $task;
        });

        $this->notify($task, $assigneeIds, $creator);

        return $task;
    }

    /** @param list<string> $assigneeIds */
    public function syncAssignees(Task $task, array $assigneeIds, ?User $by): void
    {
        $farm = $task->farm;
        $allowed = $farm ? $this->workers($farm)->pluck('id')->all() : [];
        $assigneeIds = array_values(array_intersect(array_unique($assigneeIds), $allowed));
        $existing = $task->assignees()->pluck('user_id')->all();
        $task->assignees()->whereNotIn('user_id', $assigneeIds)->whereNull('completed_at')->delete();
        $added = array_values(array_diff($assigneeIds, $existing));
        foreach ($added as $id) {
            $task->assignees()->create(['user_id' => $id]);
        }
        $this->refreshStatus($task);
        $this->notify($task, $added, $by);
    }

    /** A worker marks their part done (managers can finish an unassigned task). */
    public function complete(Task $task, User $user, ?FertilizerApplication $application = null): void
    {
        if ($task->status !== TaskStatus::Open) {
            throw ValidationException::withMessages(['task' => __('messages.task_not_open')]);
        }
        $assignee = $task->assignees()->where('user_id', $user->id)->first();
        if ($assignee) {
            if ($assignee->completed_at === null) {
                $assignee->update(['completed_at' => now(), 'fertilizer_application_id' => $application?->id]);
            }
        } elseif ($task->assignees()->exists()) {
            throw ValidationException::withMessages(['task' => __('messages.task_not_yours')]);
        } else {
            $task->assignees()->create(['user_id' => $user->id, 'completed_at' => now(), 'fertilizer_application_id' => $application?->id]);
        }
        $this->refreshStatus($task);
    }

    public function refreshStatus(Task $task): void
    {
        if ($task->status === TaskStatus::Cancelled) {
            return;
        }
        $assignees = $task->assignees()->get();
        $done = $assignees->isNotEmpty() && $assignees->every(fn (TaskAssignee $a) => $a->completed_at !== null);
        $wasOpen = $task->status === TaskStatus::Open;
        $task->update([
            'status' => $done ? TaskStatus::Done : TaskStatus::Open,
            'completed_at' => $done ? $assignees->max('completed_at') : null,
        ]);
        if ($done && $wasOpen && $task->repeat_every_days) {
            $this->repeat($task, $assignees->pluck('user_id')->all());
        }
    }

    /**
     * A repeating task (such as the next desuckering round) comes back the set number
     * of days after it was finished, for the same people.
     *
     * @param  list<string>  $assigneeIds
     */
    private function repeat(Task $task, array $assigneeIds): void
    {
        $farm = $task->farm;
        $timezone = $farm?->timezone ?: (string) config('app.timezone');
        $finished = $task->completed_at ? $task->completed_at->copy()->setTimezone($timezone) : now($timezone);
        $stillOnFarm = $farm ? $this->workers($farm)->pluck('id')->all() : [];

        $this->create($farm, $task->organization_id, [
            'land_unit_id' => $task->land_unit_id,
            'kind' => $task->kind,
            'title' => $task->title,
            'description' => $task->description,
            'due_on' => $finished->addDays((int) $task->repeat_every_days)->toDateString(),
            'repeat_every_days' => $task->repeat_every_days,
        ], array_values(array_intersect($assigneeIds, $stillOnFarm)), $task->creator, $task->source);
    }

    /**
     * Creates a task for a plan line (once per line and season, or year without a season).
     * Returns the existing task when there is one.
     *
     * @param  list<string>  $assigneeIds
     */
    public function forPlanLine(FertilizationPlanLine $line, ?User $creator, array $assigneeIds = [], ?string $dueOn = null): Task
    {
        /** @var FertilizationPlan $plan */
        $plan = FertilizationPlan::query()->withoutGlobalScopes()->findOrFail($line->fertilization_plan_id);
        $farm = Farm::query()->withoutGlobalScopes()->findOrFail($plan->farm_id);
        $today = CarbonImmutable::today();
        $period = $plan->season_id ?? Season::forFarmOn($farm, $today)?->id ?? (string) $today->year;
        $key = "fertilization:{$line->id}:{$period}";

        $existing = Task::query()->withoutGlobalScopes()->where('organization_id', $plan->organization_id)->where('source_key', $key)->first();
        if ($existing) {
            if ($assigneeIds !== []) {
                $this->syncAssignees($existing, [...$existing->assignees()->pluck('user_id')->all(), ...$assigneeIds], $creator);
            }

            return $existing;
        }
        $line->loadMissing(['item', 'stage']);

        // Written in the organization's language, since the task is shared by its members.
        return $this->withLocale($this->locale($plan->organization_id), fn () => $this->create($farm, $plan->organization_id, [
            'title' => __('messages.task_fertilizer_title', ['item' => $line->item?->name, 'plan' => $plan->name]),
            'description' => collect([$line->stage?->name, $line->timing, $line->method->getLabel(), $line->notes])->filter()->implode(' · '),
            'kind' => TaskKind::Fertilizer,
            'due_on' => $dueOn ?? $today->toDateString(),
            'fertilization_plan_line_id' => $line->id,
        ], $assigneeIds, $creator, TaskSource::FertilizationPlan, $key));
    }

    /** Daily: tasks for active plans whose line stage the crop calendar expects today. Returns how many were created. */
    public function createDueFertilizationTasks(): int
    {
        $created = 0;
        $today = CarbonImmutable::today();
        FertilizationPlan::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('is_active', true)->where('auto_tasks', true)
            ->with('lines')->chunkById(100, function ($plans) use (&$created, $today): void {
                foreach ($plans as $plan) {
                    $farm = Farm::query()->withoutGlobalScopes()->find($plan->farm_id);
                    $calendar = $farm ? $this->calendars->for($farm, $plan->crop_id, $plan->crop_variety_id) : null;
                    if (! $farm || ! $calendar) {
                        continue;
                    }
                    $planted = Plant::query()->withoutGlobalScopes()->where('farm_id', $farm->id)->where('crop_id', $plan->crop_id)
                        ->whereNotNull('planted_at')->whereNull('deleted_at')->limit(5000)->pluck('planted_at');
                    $reference = $this->calendars->referenceDate($calendar, $farm, $today, $planted);
                    $due = $this->calendars->expectedOn($calendar, $today, $reference)->pluck('growth_stage_id')->all();
                    foreach ($plan->lines as $line) {
                        if ($line->growth_stage_id && in_array($line->growth_stage_id, $due, true)) {
                            $task = $this->forPlanLine($line, null);
                            $created += $task->wasRecentlyCreated ? 1 : 0;
                        }
                    }
                }
            });

        return $created;
    }

    /**
     * Daily: a watering task for each active irrigation plan whose watering is due, on farms
     * that keep automatic watering tasks on. One task per plan line and due day. Returns how
     * many were created.
     */
    public function createDueIrrigationTasks(?CarbonImmutable $today = null): int
    {
        $created = 0;
        $schedule = app(IrrigationSchedule::class);
        IrrigationPlan::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('is_active', true)->where('auto_tasks', true)
            ->with(['lines.stage', 'lines.source', 'landUnit'])
            ->chunkById(100, function ($plans) use (&$created, $schedule, $today): void {
                foreach ($plans as $plan) {
                    $farm = Farm::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('irrigation_tasks', true)->find($plan->farm_id);
                    if (! $farm) {
                        continue;
                    }
                    $on = $today ?? CarbonImmutable::now($farm->timezone)->startOfDay();
                    $units = $plan->land_unit_id ? $schedule->below([$plan->land_unit_id]) : [];
                    $planted = Plant::query()->withoutGlobalScopes()->where('farm_id', $farm->id)->where('crop_id', $plan->crop_id)
                        ->when($units !== [], fn ($q) => $q->whereIn('land_unit_id', $units))
                        ->whereNotNull('planted_at')->whereNull('deleted_at')->limit(5000)->pluck('planted_at');
                    $line = $schedule->lineFor($plan, $farm, $planted, $on);
                    if (! $line) {
                        continue;
                    }
                    $path = $plan->land_unit_id ? $schedule->path([$plan->land_unit_id]) : [];
                    $due = $schedule->due($line, $schedule->lastWatering($farm, array_values(array_unique([...$path, ...$units])), [], $on), $on);
                    if (! $due || $due['due']->greaterThan($on)) {
                        continue;
                    }
                    $key = "irrigation:{$line->id}:{$due['due']->toDateString()}";
                    if (Task::query()->withoutGlobalScopes()->where('organization_id', $plan->organization_id)->where('source_key', $key)->exists()) {
                        continue;
                    }
                    $area = $plan->landUnit?->name;
                    $this->withLocale($this->locale($plan->organization_id), fn () => $this->create($farm, $plan->organization_id, [
                        'title' => $area ? __('messages.task_watering_title', ['area' => $area]) : __('messages.task_watering_farm_title', ['plan' => $plan->name]),
                        'description' => collect([$plan->name, $line->stage?->name, $line->summary(), $line->notes])->filter()->implode(' · '),
                        'kind' => TaskKind::Irrigation,
                        'due_on' => $due['due']->toDateString(),
                        'land_unit_id' => $plan->land_unit_id,
                    ], [], null, TaskSource::IrrigationPlan, $key));
                    $created++;
                }
            });

        return $created;
    }

    /** A maintenance task when an equipment's service comes due (once per service point). */
    public function forEquipmentService(Equipment $equipment, float $dueHours): Task
    {
        $key = "service:{$equipment->id}:".rtrim(rtrim(number_format($dueHours, 1, '.', ''), '0'), '.');
        $existing = Task::query()->withoutGlobalScopes()->where('organization_id', $equipment->organization_id)->where('source_key', $key)->first();
        if ($existing) {
            return $existing;
        }
        $farm = $equipment->farm_id ? Farm::query()->withoutGlobalScopes()->find($equipment->farm_id) : null;

        return $this->withLocale($this->locale($equipment->organization_id), fn () => $this->create($farm, $equipment->organization_id, [
            'title' => __('messages.task_service_title', ['name' => $equipment->name]),
            'description' => __('messages.task_service_body', ['hours' => rtrim(rtrim(number_format($dueHours, 1, '.', ''), '0'), '.')]),
            'kind' => TaskKind::Maintenance,
            'due_on' => today()->toDateString(),
            'equipment_id' => $equipment->id,
        ], [], null, TaskSource::EquipmentService, $key));
    }

    private function locale(string $organizationId): string
    {
        return (string) (Organization::query()->find($organizationId)?->default_locale ?: config('app.locale'));
    }

    /** @param list<string> $userIds */
    private function notify(Task $task, array $userIds, ?User $by): void
    {
        $users = User::query()->whereIn('id', array_values(array_diff($userIds, $by ? [$by->id] : [])))->get();
        if ($users->isNotEmpty()) {
            Notification::send($users, new TaskAssigned($task->id));
        }
    }
}

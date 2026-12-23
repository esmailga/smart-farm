<?php

namespace App\Domains\Tasks\Services;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Calendar\Services\CropCalendars;
use App\Domains\Calendar\Services\CropCycle;
use App\Domains\Calendar\Services\CropCycles;
use App\Domains\Equipment\Models\Equipment;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Season;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Fertilization\Models\FertilizationPlanLine;
use App\Domains\Fertilization\Models\FertilizerApplication;
use App\Domains\Irrigation\Models\IrrigationPlan;
use App\Domains\Irrigation\Models\IrrigationPlanLine;
use App\Domains\Irrigation\Services\IrrigationSchedule;
use App\Domains\Tasks\Enums\TaskKind;
use App\Domains\Tasks\Enums\TaskSource;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Models\TaskAssignee;
use App\Domains\Tasks\Notifications\TaskAssigned;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use App\Support\LocalDay;
use App\Support\Localization\Locales;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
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
        private readonly CropCycles $cycles,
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

        // 'text' writes a task of the system's own in every language; the plain columns keep the organization's.
        $texts = isset($data['text'])
            ? collect(Locales::codes())->mapWithKeys(fn (string $code) => [$code => $this->withLocale($code, $data['text'])])->all()
            : ($data['texts'] ?? null);
        $text = isset($data['text']) ? $texts[$this->locale($organizationId)] : $data;

        $task = DB::transaction(function () use ($farm, $organizationId, $data, $text, $texts, $assigneeIds, $creator, $source, $sourceKey): Task {
            $task = Task::query()->create([
                'organization_id' => $organizationId,
                'farm_id' => $farm?->id,
                'land_unit_id' => $data['land_unit_id'] ?? null,
                'kind' => $data['kind'] ?? TaskKind::General,
                'title' => $text['title'],
                'description' => $text['description'] ?? null,
                'texts' => $texts,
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
            'title' => $task->getRawOriginal('title'),
            'description' => $task->getRawOriginal('description'),
            'texts' => $task->texts,
            'due_on' => $finished->addDays((int) $task->repeat_every_days)->toDateString(),
            'repeat_every_days' => $task->repeat_every_days,
        ], array_values(array_intersect($assigneeIds, $stillOnFarm)), $task->creator, $task->source);
    }

    /**
     * Creates a task for a plan line (once per line and season, or year without a season; for
     * fertilizer given again every few days, once per time). Returns the existing task when
     * there is one.
     *
     * @param  list<string>  $assigneeIds
     * @param  CropCycle|null  $cycle  the section the task is for, when its calendar counts from its own day
     */
    public function forPlanLine(FertilizationPlanLine $line, ?User $creator, array $assigneeIds = [], ?string $dueOn = null, ?CropCycle $cycle = null): Task
    {
        /** @var FertilizationPlan $plan */
        $plan = FertilizationPlan::query()->withoutGlobalScopes()->findOrFail($line->fertilization_plan_id);
        $farm = Farm::query()->withoutGlobalScopes()->findOrFail($plan->farm_id);
        $today = $farm->today();
        $section = $cycle?->section;
        $period = match (true) {
            (bool) $line->every_days => $today->toDateString(),
            $section !== null => (string) $cycle->reference?->toDateString(),
            default => $plan->season_id ?? Season::forFarmOn($farm, $today)?->id ?? (string) $today->year,
        };
        $key = "fertilization:{$line->id}:".($section !== null ? "{$section}:" : '').$period;

        $existing = Task::query()->withoutGlobalScopes()->where('organization_id', $plan->organization_id)->where('source_key', $key)->first()
            ?? ($line->every_days ? $this->rounds($line, $section)->where('status', TaskStatus::Open)->first() : null);
        if ($existing) {
            if ($assigneeIds !== []) {
                $this->syncAssignees($existing, [...$existing->assignees()->pluck('user_id')->all(), ...$assigneeIds], $creator);
            }

            return $existing;
        }
        $line->loadMissing(['item', 'stage']);
        $area = $section !== null ? LandUnit::query()->withoutGlobalScopes()->find($section)?->name : null;

        return $this->create($farm, $plan->organization_id, [
            'text' => fn (): array => [
                'title' => $area !== null
                    ? __('messages.task_fertilizer_area_title', ['item' => $line->item?->name, 'plan' => $plan->name, 'area' => $area])
                    : __('messages.task_fertilizer_title', ['item' => $line->item?->name, 'plan' => $plan->name]),
                'description' => collect([$line->schedule(), $line->method->getLabel(), $line->notes])->filter()->implode(' · '),
            ],
            'kind' => TaskKind::Fertilizer,
            'due_on' => $dueOn ?? $today->toDateString(),
            'fertilization_plan_line_id' => $line->id,
            'land_unit_id' => $section,
        ], $assigneeIds, $creator, TaskSource::FertilizationPlan, $key);
    }

    /**
     * Daily: tasks for active plans whose line the crop calendar expects today, and for
     * fertilizer whose next time has come. Returns how many were created.
     */
    public function createDueFertilizationTasks(): int
    {
        $created = 0;
        FertilizationPlan::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('is_active', true)->where('auto_tasks', true)
            ->with(['lines.amounts'])->chunkById(100, function ($plans) use (&$created): void {
                foreach ($plans as $plan) {
                    $farm = Farm::query()->withoutGlobalScopes()->find($plan->farm_id);
                    if (! $farm) {
                        continue;
                    }
                    foreach ($this->dueLines($plan, $farm, $farm->today()) as [$line, $cycle]) {
                        $task = $this->forPlanLine($line, null, [], null, $cycle);
                        $created += $task->wasRecentlyCreated ? 1 : 0;
                    }
                }
            });

        return $created;
    }

    /**
     * The lines of a fertilization plan to apply today, with the section when it follows its
     * own planting date or cut. A line without a stage is due only when it is given again
     * every few days.
     *
     * @return list<array{0: FertilizationPlanLine, 1: CropCycle}>
     */
    public function dueLines(FertilizationPlan $plan, Farm $farm, CarbonImmutable $today): array
    {
        $calendar = $this->calendars->for($farm, $plan->crop_id, $plan->crop_variety_id);
        $cycles = $calendar ? $this->cycles->on($farm, $calendar, $plan->crop_id, $plan->crop_variety_id, $today)
            : [new CropCycle(null, null, $this->cycles->plantedDates($farm, $plan->crop_id, $plan->crop_variety_id))];
        $due = [];
        foreach ($cycles as $cycle) {
            $stages = $calendar ? $this->cycles->expected($calendar, $cycle, $today)->pluck('growth_stage_id')->all() : [];
            foreach ($plan->lines as $line) {
                $now = $line->growth_stage_id ? in_array($line->growth_stage_id, $stages, true) : (bool) $line->every_days;
                if ($now && $this->covers($line, $cycle, $today) && $this->roundIsDue($line, $cycle->section, $today)) {
                    $due[] = [$line, $cycle];
                }
            }
        }

        return $due;
    }

    /** Whether the line is for trees of these ages, and has an amount for the section (or none yet). */
    private function covers(FertilizationPlanLine $line, CropCycle $cycle, CarbonImmutable $today): bool
    {
        if (! $line->age()->isAny() && ! $cycle->plantedDates->contains(fn (mixed $d) => $line->age()->includes((string) $d, $today))) {
            return false;
        }
        $areas = $line->amounts->pluck('land_unit_id');
        if ($areas->isEmpty() || $areas->contains(null)) {
            return true;
        }
        if ($cycle->section !== null) {
            return $areas->intersect($this->cycles->withAncestors($cycle->section))->isNotEmpty();
        }

        // Everything else on the farm: nothing is left when each section of the line has its own task.
        return $areas->diff($cycle->ownSections)->isNotEmpty();
    }

    /** Fertilizer given again every few days waits that long after the last time, and for an open task to be done. */
    private function roundIsDue(FertilizationPlanLine $line, ?string $section, CarbonImmutable $today): bool
    {
        if (! $line->every_days) {
            return true;
        }
        $task = $this->rounds($line, $section)->orderByDesc('due_on')->first();
        if ($task && $this->rounds($line, $section)->where('status', TaskStatus::Open)->exists()) {
            return false;
        }
        $given = FertilizerApplication::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('fertilization_plan_line_id', $line->id)
            ->when($section, fn ($q, $id) => $q->whereHas('areas', fn ($q) => $q->whereNull('land_unit_id')->orWhereIn('land_unit_id', $this->cycles->withAncestors($id))))
            ->max('applied_on');
        $last = max(array_filter([
            $given ? substr((string) $given, 0, 10) : null,
            // Done without recording an application, or cancelled: that time has passed.
            $task && ! $given ? ($task->completed_at ?? $task->due_on)?->toDateString() : null,
            $task?->status === TaskStatus::Cancelled ? $task->due_on?->toDateString() : null,
        ]) ?: [null]);

        return $last === null || CarbonImmutable::parse($last)->addDays($line->every_days)->lte($today);
    }

    /** @return Builder<Task> the tasks made for a line, for one section or for the plan as a whole */
    private function rounds(FertilizationPlanLine $line, ?string $section): Builder
    {
        return Task::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('source', TaskSource::FertilizationPlan)
            ->where('fertilization_plan_line_id', $line->id)
            ->when($section, fn ($q, $id) => $q->where('land_unit_id', $id), fn ($q) => $q->whereNull('land_unit_id'));
    }

    /**
     * Daily: a watering task for each active irrigation plan whose watering is due, on farms
     * that keep automatic watering tasks on. One task per plan line and due day, for each
     * section when it follows its own planting date or cut. Returns how many were created.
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
                    $units = $plan->land_unit_id ? $schedule->below([$plan->land_unit_id]) : null;
                    $calendar = $this->calendars->for($farm, $plan->crop_id, $plan->crop_variety_id);
                    $cycles = $calendar ? $this->cycles->on($farm, $calendar, $plan->crop_id, $plan->crop_variety_id, $on, $units)
                        : [new CropCycle(null, null, $this->cycles->plantedDates($farm, $plan->crop_id, $plan->crop_variety_id, $units))];
                    foreach ($cycles as $cycle) {
                        $stages = $calendar ? $this->cycles->expected($calendar, $cycle, $on)->pluck('growth_stage_id')->all() : [];
                        foreach ($schedule->linesFor($plan, $stages, $cycle->plantedDates, $on) as $line) {
                            $created += $this->wateringTask($schedule, $plan, $line, $farm, $cycle->section, $units ?? [], $on) ? 1 : 0;
                        }
                    }
                }
            });

        return $created;
    }

    /** @param list<string> $units  areas inside the plan's area */
    private function wateringTask(IrrigationSchedule $schedule, IrrigationPlan $plan, IrrigationPlanLine $line, Farm $farm, ?string $section, array $units, CarbonImmutable $on): bool
    {
        $areaId = $section ?? $plan->land_unit_id;
        $covered = match (true) {
            $section !== null => [...$schedule->path([$section]), ...$schedule->below([$section])],
            $areaId !== null => [...$schedule->path([$areaId]), ...$units],
            default => [],
        };
        $due = $schedule->due($line, $schedule->lastWatering($farm, array_values(array_unique($covered)), [], $on, $line), $on);
        if (! $due || $due['due']->greaterThan($on)) {
            return false;
        }
        $key = "irrigation:{$line->id}:".($section !== null ? "{$section}:" : '').$due['due']->toDateString();
        $tasks = fn () => Task::query()->withoutGlobalScopes()->where('organization_id', $plan->organization_id);
        // Never watered yet: the first watering stays due, so its open task is enough.
        if ($tasks()->where('source_key', $key)->exists() || ($due['last'] === null && $tasks()->whereNull('deleted_at')->where('status', TaskStatus::Open)
            ->where('source_key', 'like', "irrigation:{$line->id}:".($section !== null ? "{$section}:" : '').'%')->exists())) {
            return false;
        }
        $area = $section !== null ? LandUnit::query()->withoutGlobalScopes()->find($section) : $plan->landUnit;
        $this->create($farm, $plan->organization_id, [
            'text' => fn (): array => [
                'title' => $area ? __('messages.task_watering_title', ['area' => $area->name]) : __('messages.task_watering_farm_title', ['plan' => $plan->name]),
                'description' => collect([$plan->name, $line->stage?->name, $line->summary(), $this->waterTotal($line, $area), $line->notes])->filter()->implode(' · '),
            ],
            'kind' => TaskKind::Irrigation,
            'due_on' => $due['due']->toDateString(),
            'land_unit_id' => $areaId,
        ], [], null, TaskSource::IrrigationPlan, $key);

        return true;
    }

    /** What the area gets in all, for a line given per square metre and trees of any age. */
    private function waterTotal(IrrigationPlanLine $line, ?LandUnit $area): ?string
    {
        if ($line->litres_per_m2 === null || ! $area?->area_m2 || ! $line->age()->isAny()) {
            return null;
        }

        return __('history.water_total', ['total' => rtrim(rtrim(number_format((float) $line->litres_per_m2 * (float) $area->area_m2 / 1000, 1, '.', ''), '0'), '.')]);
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

        return $this->create($farm, $equipment->organization_id, [
            'text' => fn (): array => [
                'title' => __('messages.task_service_title', ['name' => $equipment->name]),
                'description' => __('messages.task_service_body', ['hours' => rtrim(rtrim(number_format($dueHours, 1, '.', ''), '0'), '.')]),
            ],
            'kind' => TaskKind::Maintenance,
            'due_on' => ($farm?->today() ?? LocalDay::in(null))->toDateString(),
            'equipment_id' => $equipment->id,
        ], [], null, TaskSource::EquipmentService, $key);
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

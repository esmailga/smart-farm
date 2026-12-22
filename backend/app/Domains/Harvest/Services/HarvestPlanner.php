<?php

namespace App\Domains\Harvest\Services;

use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Models\Season;
use App\Domains\Farms\Services\LandUnitHierarchy;
use App\Domains\Harvest\Enums\HarvestPlanStatus;
use App\Domains\Harvest\Models\HarvestPlan;
use App\Domains\Inventory\Models\Harvest;
use App\Domains\Tasks\Enums\TaskKind;
use App\Domains\Tasks\Enums\TaskSource;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Services\TaskBoard;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Plans harvests (or qat cuts) per area. The expected yield is typed in, or worked
 * out from the latest fruit count and the sample fruits' average weight. A plan can
 * send a harvest task to a picking crew, and a plan that repeats (a cut every N
 * days) creates the next one when it is done.
 */
class HarvestPlanner
{
    public function __construct(
        private readonly FruitCounter $counter,
        private readonly SampleFruits $fruits,
        private readonly TaskBoard $tasks,
        private readonly CropCatalogue $catalogue,
        private readonly LandUnitHierarchy $hierarchy,
    ) {}

    /**
     * @param  array{land_unit_id: string, crop_id?: string|null, crop_variety_id?: string|null, planned_on: string,
     *     expected_kg?: float|string|null, avg_fruit_g?: float|string|null, repeat_every_days?: int|null, notes?: string|null}  $data
     * @param  list<string>  $crew  workers who get the harvest task
     */
    public function plan(Farm $farm, array $data, array $crew = [], ?User $by = null): HarvestPlan
    {
        $unit = LandUnit::query()->where('farm_id', $farm->id)->findOrFail($data['land_unit_id']);
        $cropId = $data['crop_id'] ?? $this->areaCrop($unit);
        if ($cropId === null) {
            throw ValidationException::withMessages(['crop_id' => __('messages.harvest_choose_crop')]);
        }
        $selection = $this->catalogue->resolveSelection($farm->organization_id, $cropId, $data['crop_variety_id'] ?? null, null, allowHidden: true);
        $day = Carbon::parse($data['planned_on']);

        [$expected, $source, $avg] = $this->expected($farm, $unit, $selection['crop_id'], $selection['crop_variety_id'], $data);

        return DB::transaction(function () use ($farm, $unit, $selection, $day, $expected, $source, $avg, $data, $crew, $by): HarvestPlan {
            $plan = HarvestPlan::query()->create([
                'farm_id' => $farm->id,
                'land_unit_id' => $unit->id,
                'season_id' => Season::forFarmOn($farm, $day)?->id,
                'crop_id' => $selection['crop_id'],
                'crop_variety_id' => $selection['crop_variety_id'],
                'planned_on' => $day->toDateString(),
                'expected_kg' => $expected,
                'expected_source' => $source,
                'avg_fruit_g' => $avg,
                'repeat_every_days' => $data['repeat_every_days'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $by?->id,
            ]);
            if ($crew !== []) {
                $this->sendTask($plan, $crew, $by);
            }

            return $plan;
        });
    }

    /**
     * Creates (or adds workers to) the plan's harvest task.
     *
     * @param  list<string>  $crew
     */
    public function sendTask(HarvestPlan $plan, array $crew, ?User $by): Task
    {
        if ($plan->task_id && ($task = Task::query()->find($plan->task_id))) {
            $this->tasks->syncAssignees($task, [...$task->assignees()->pluck('user_id')->all(), ...$crew], $by);

            return $task;
        }
        $farm = Farm::query()->withoutGlobalScopes()->findOrFail($plan->farm_id);
        $locale = Organization::query()->whereKey($plan->organization_id)->value('default_locale') ?: 'ar';
        $previous = app()->getLocale();
        app()->setLocale($locale);
        try {
            $crop = $this->catalogue->byId($plan->organization_id)->get($plan->crop_id);
            $task = $this->tasks->create($farm, $plan->organization_id, [
                'title' => __('messages.task_harvest_title', ['crop' => $crop['name'] ?? '', 'area' => $plan->landUnit?->name ?? '']),
                'description' => collect([
                    $plan->expected_kg !== null ? __('messages.task_harvest_expected', ['kg' => rtrim(rtrim((string) $plan->expected_kg, '0'), '.')]) : null,
                    $plan->notes,
                ])->filter()->implode(' · '),
                'kind' => TaskKind::Harvest,
                'land_unit_id' => $plan->land_unit_id,
                'due_on' => $plan->planned_on->toDateString(),
            ], $crew, $by, TaskSource::HarvestPlan, "harvest_plan:{$plan->id}");
        } finally {
            app()->setLocale($previous);
        }
        $plan->update(['task_id' => $task->id]);

        return $task;
    }

    /** Links a logged harvest to its plan: the plan is done, its task closed, and a repeating plan rolls on. */
    public function fulfil(HarvestPlan $plan, Harvest $harvest, ?User $by = null): void
    {
        if ($plan->status !== HarvestPlanStatus::Planned) {
            return;
        }
        DB::transaction(function () use ($plan, $harvest, $by): void {
            $plan->update(['status' => HarvestPlanStatus::Done]);
            if ($plan->task_id && ($task = Task::query()->find($plan->task_id)) && $task->status === TaskStatus::Open) {
                $task->assignees()->whereNull('completed_at')->update(['completed_at' => now()]);
                if (! $task->assignees()->exists() && $by) {
                    $task->assignees()->create(['user_id' => $by->id, 'completed_at' => now()]);
                }
                $this->tasks->refreshStatus($task);
            }
            if ($plan->repeat_every_days) {
                $this->repeat($plan, $harvest->harvested_on->copy()->addDays($plan->repeat_every_days), $by);
            }
        });
    }

    public function cancel(HarvestPlan $plan): void
    {
        if ($plan->status !== HarvestPlanStatus::Planned) {
            throw ValidationException::withMessages(['plan' => __('messages.harvest_plan_not_open')]);
        }
        DB::transaction(function () use ($plan): void {
            $plan->update(['status' => HarvestPlanStatus::Cancelled]);
            if ($plan->task_id && ($task = Task::query()->find($plan->task_id)) && $task->status === TaskStatus::Open) {
                $task->update(['status' => TaskStatus::Cancelled]);
            }
        });
    }

    /** Expected kg of a plan, recomputed from the latest fruit count when it came from one. */
    public function refreshExpected(HarvestPlan $plan): HarvestPlan
    {
        if ($plan->expected_source !== 'fruit_count' || $plan->status !== HarvestPlanStatus::Planned) {
            return $plan;
        }
        $farm = Farm::query()->withoutGlobalScopes()->findOrFail($plan->farm_id);
        $unit = LandUnit::query()->withoutGlobalScopes()->find($plan->land_unit_id);
        if ($unit) {
            [$expected, , $avg] = $this->expected($farm, $unit, $plan->crop_id, $plan->crop_variety_id, ['avg_fruit_g' => $plan->avg_fruit_g]);
            if ($expected !== null) {
                $plan->update(['expected_kg' => $expected, 'avg_fruit_g' => $avg]);
            }
        }

        return $plan;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: string|null, 1: string, 2: string|null}
     */
    private function expected(Farm $farm, LandUnit $unit, string $cropId, ?string $varietyId, array $data): array
    {
        if (isset($data['expected_kg']) && $data['expected_kg'] !== '' && $data['expected_kg'] !== null) {
            return [(string) $data['expected_kg'], 'manual', isset($data['avg_fruit_g']) ? (string) $data['avg_fruit_g'] : null];
        }
        $count = FruitCounter::countable($cropId) ? $this->counter->estimateFor($unit, $cropId) : null;
        $avg = isset($data['avg_fruit_g']) && $data['avg_fruit_g'] !== null && $data['avg_fruit_g'] !== ''
            ? (float) $data['avg_fruit_g']
            : $this->fruits->averageWeight($farm, $cropId, $varietyId);
        if ($count === null || $avg === null) {
            return [null, 'manual', $avg !== null ? (string) $avg : null];
        }

        return [number_format($count->estimated_total * $avg / 1000, 3, '.', ''), 'fruit_count', (string) $avg];
    }

    private function repeat(HarvestPlan $plan, Carbon $on, ?User $by): void
    {
        $farm = Farm::query()->withoutGlobalScopes()->findOrFail($plan->farm_id);
        $next = HarvestPlan::query()->create([
            'organization_id' => $plan->organization_id,
            'farm_id' => $plan->farm_id,
            'land_unit_id' => $plan->land_unit_id,
            'season_id' => Season::forFarmOn($farm, $on)?->id,
            'crop_id' => $plan->crop_id,
            'crop_variety_id' => $plan->crop_variety_id,
            'planned_on' => $on->toDateString(),
            'expected_kg' => $plan->expected_source === 'manual' ? $plan->expected_kg : null,
            'expected_source' => $plan->expected_source,
            'avg_fruit_g' => $plan->avg_fruit_g,
            'repeat_every_days' => $plan->repeat_every_days,
            'notes' => $plan->notes,
            'created_by' => $by?->id,
        ]);
        $plan->update(['next_plan_id' => $next->id]);
        $this->refreshExpected($next);

        // The same crew is asked again.
        $crew = $plan->task_id ? Task::query()->find($plan->task_id)?->assignees()->pluck('user_id')->all() ?? [] : [];
        if ($crew !== []) {
            $this->sendTask($next, $crew, $by);
        }
    }

    private function areaCrop(LandUnit $unit): ?string
    {
        $crops = Plant::query()
            ->whereIn('land_unit_id', $this->hierarchy->descendantIds($unit))
            ->whereNotNull('crop_id')->distinct()->pluck('crop_id');

        return match ($crops->count()) {
            0 => $unit->crop_id,
            1 => $crops->first(),
            default => null,
        };
    }
}

<?php

namespace App\Domains\Irrigation\Services;

use App\Domains\Calendar\Services\CropCalendars;
use App\Domains\Calendar\Services\CropCycles;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Season;
use App\Domains\Irrigation\Models\IrrigationPlan;
use App\Domains\Irrigation\Models\IrrigationPlanLine;
use App\Domains\Irrigation\Models\Watering;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which irrigation plan and line apply to some trees or an area, when they were last
 * watered, and whether a watering is due or late.
 */
class IrrigationSchedule
{
    public function __construct(private readonly CropCalendars $calendars, private readonly CropCycles $cycles) {}

    /**
     * The most specific active plan: area and variety, then area and crop, then variety,
     * then crop. A plan for a smaller area wins over one for a bigger area containing it,
     * and a plan for the current season over one for any season.
     *
     * @param  list<string>  $unitPath  the area and every area above it, smallest first
     */
    public function planFor(Farm $farm, string $cropId, ?string $varietyId, array $unitPath, ?CarbonImmutable $on = null): ?IrrigationPlan
    {
        $on ??= CarbonImmutable::now($farm->timezone)->startOfDay();
        $season = Season::forFarmOn($farm, $on)?->id;

        return IrrigationPlan::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->where('farm_id', $farm->id)->where('crop_id', $cropId)->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('crop_variety_id')->when($varietyId, fn ($q) => $q->orWhere('crop_variety_id', $varietyId)))
            ->where(fn ($q) => $q->whereNull('land_unit_id')->when($unitPath !== [], fn ($q) => $q->orWhereIn('land_unit_id', $unitPath)))
            ->where(fn ($q) => $q->whereNull('season_id')->when($season, fn ($q) => $q->orWhere('season_id', $season)))
            ->with(['lines.stage', 'lines.source', 'landUnit'])->get()
            ->sortByDesc(fn (IrrigationPlan $plan) => ($plan->land_unit_id ? 1000 - (int) array_search($plan->land_unit_id, $unitPath, true) * 10 : 0)
                + ($plan->crop_variety_id ? 2 : 0) + ($plan->season_id ? 1 : 0))
            ->first();
    }

    /**
     * The line for today: one whose growth stage the crop calendar expects, or else the
     * line with no stage (all year). A line for the trees' age wins over one for any age.
     *
     * @param  Collection<int, mixed>  $plantedDates
     * @param  list<string>  $units  the trees' area and those above it, for a calendar that counts from the last cut
     * @param  list<string>  $plantIds
     */
    public function lineFor(IrrigationPlan $plan, Farm $farm, Collection $plantedDates, ?CarbonImmutable $on = null, array $units = [], array $plantIds = []): ?IrrigationPlanLine
    {
        $on ??= CarbonImmutable::now($farm->timezone)->startOfDay();
        $plan->loadMissing('lines');
        $due = [];
        if ($plan->lines->whereNotNull('growth_stage_id')->isNotEmpty() && ($calendar = $this->calendars->for($farm, $plan->crop_id, $plan->crop_variety_id))) {
            $reference = $this->cycles->reference($calendar, $farm, $on, $plantedDates, $units, $plantIds);
            $due = $this->calendars->expectedOn($calendar, $on, $reference)->pluck('growth_stage_id')->all();
        }
        $dates = $plantedDates->filter()->map(fn (mixed $d) => CarbonImmutable::parse($d)->toDateString())->sort()->values();
        $planted = $dates->isEmpty() ? null : $dates[intdiv($dates->count() - 1, 2)];

        return $this->pick($plan->lines->filter(fn (IrrigationPlanLine $l) => $l->age()->includes($planted, $on)), $due);
    }

    /**
     * Every line that applies today when the trees are of different ages: one for each age
     * the plan has lines for, or the single line for any age.
     *
     * @param  list<string>  $stages  expected today
     * @param  Collection<int, mixed>  $plantedDates
     * @return Collection<int, IrrigationPlanLine>
     */
    public function linesFor(IrrigationPlan $plan, array $stages, Collection $plantedDates, CarbonImmutable $on): Collection
    {
        $lines = collect();
        $dates = $plantedDates->filter()->map(fn (mixed $d) => CarbonImmutable::parse($d)->toDateString())->unique();
        foreach ($dates->isEmpty() ? [null] : $dates as $planted) {
            $lines->push($this->pick($plan->lines->filter(fn (IrrigationPlanLine $l) => $l->age()->includes($planted, $on)), $stages));
        }

        return $lines->filter()->unique('id')->values();
    }

    /**
     * @param  Collection<int, IrrigationPlanLine>  $lines
     * @param  list<string>  $stages
     */
    private function pick(Collection $lines, array $stages): ?IrrigationPlanLine
    {
        return $lines->filter(fn (IrrigationPlanLine $l) => $l->growth_stage_id === null || in_array($l->growth_stage_id, $stages, true))
            ->sortBy(fn (IrrigationPlanLine $l) => [$l->growth_stage_id === null ? 1 : 0, $l->age()->isAny() ? 1 : 0, $l->sort])->first();
    }

    /**
     * The latest watering that covers the area or the trees: one on the area, an area above
     * or inside it, the whole farm, or naming one of the trees.
     *
     * @param  list<string>  $units
     * @param  list<string>  $plantIds
     * @param  IrrigationPlanLine|null  $for  skips waterings recorded for trees of another age
     */
    public function lastWatering(Farm $farm, array $units, array $plantIds = [], ?CarbonImmutable $before = null, ?IrrigationPlanLine $for = null): ?Watering
    {
        return $this->waterings($farm, $units, $plantIds)
            ->when($for !== null && ! $for->age()->isAny(), fn ($q) => $q->where(fn ($q) => $q->whereNull('irrigation_plan_line_id')
                ->orWhereNotIn('irrigation_plan_line_id', IrrigationPlanLine::query()->where('irrigation_plan_id', $for->irrigation_plan_id)
                    ->where(fn ($q) => $q->whereNotNull('age_from')->orWhereNotNull('age_to'))
                    ->whereRaw('(age_from, age_to) IS DISTINCT FROM (?::smallint, ?::smallint)', [$for->age_from, $for->age_to])->select('id'))))
            ->when($before, fn ($q, $before) => $q->whereDate('watered_on', '<=', $before))
            ->orderByDesc('watered_on')->orderByDesc('created_at')->first();
    }

    /**
     * @param  list<string>  $units
     * @param  list<string>  $plantIds
     * @return Builder<Watering>
     */
    public function waterings(Farm $farm, array $units, array $plantIds = [])
    {
        return Watering::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('farm_id', $farm->id)
            ->where(function ($q) use ($units, $plantIds) {
                $q->where(fn ($q) => $q->whereNull('land_unit_id')->where('plant_count', 0));
                if ($units !== []) {
                    $q->orWhereIn('land_unit_id', $units);
                }
                if ($plantIds !== []) {
                    $q->orWhereIn('id', DB::table('watering_plants')->whereIn('plant_id', $plantIds)->select('watering_id'));
                }
            });
    }

    /**
     * When the next watering is due, and how many days late it is (0 when not late).
     *
     * @return array{last: CarbonImmutable|null, due: CarbonImmutable, late_days: int}|null null when the line sets no frequency
     */
    public function due(IrrigationPlanLine $line, ?Watering $last, CarbonImmutable $on): ?array
    {
        if (! $line->every_days) {
            return null;
        }
        // Whole days, in the farm's time zone like $on.
        $on = $on->startOfDay();
        $lastOn = $last ? CarbonImmutable::parse($last->watered_on->toDateString(), $on->getTimezone()) : null;
        $due = $lastOn ? $lastOn->addDays($line->every_days) : $on;

        return ['last' => $lastOn, 'due' => $due, 'late_days' => max(0, (int) round($due->diffInDays($on, false)))];
    }

    /** @param list<string> $ids  @return list<string> the areas and every area above them, smallest first */
    public function path(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = DB::select(<<<'SQL'
            WITH RECURSIVE up AS (
                SELECT id, parent_id, 0 AS depth FROM land_units WHERE id = ANY(?::uuid[])
                UNION SELECT u.id, u.parent_id, up.depth + 1 FROM land_units u JOIN up ON u.id = up.parent_id
            ) SELECT id, MIN(depth) AS depth FROM up GROUP BY id ORDER BY MIN(depth)
            SQL, ['{'.implode(',', $ids).'}']);

        return array_column($rows, 'id');
    }

    /** @param list<string> $ids  @return list<string> the areas and every area inside them */
    public function below(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = DB::select(<<<'SQL'
            WITH RECURSIVE down AS (
                SELECT id FROM land_units WHERE id = ANY(?::uuid[])
                UNION SELECT u.id FROM land_units u JOIN down ON u.parent_id = down.id WHERE u.deleted_at IS NULL
            ) SELECT id FROM down
            SQL, ['{'.implode(',', $ids).'}']);

        return array_column($rows, 'id');
    }
}

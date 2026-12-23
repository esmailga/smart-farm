<?php

namespace App\Domains\Analytics\Services;

use App\Domains\Analytics\Support\ReportTable;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Health\Enums\CaseOutcome;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Services\HealthReports;
use App\Http\Presenters\MapPresenter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * How a disease moves over the farm, which trees stand close to sick ones, and how cases
 * ended after each treatment.
 */
class DiseaseAnalysis
{
    /** A case of the same disease on the same tree within this time after closing is the disease coming back. */
    private const RETURN_DAYS = 180;

    public const DISTANCES = [5, 10, 20, 50];

    public function __construct(
        private readonly HealthReports $health,
        private readonly MapPresenter $presenter,
    ) {}

    /**
     * @param  list<string>  $conditions
     * @return array<string, mixed>
     */
    public function for(Farm $farm, array $conditions, CarbonImmutable $from, CarbonImmutable $to, int $distance, bool $advanced): array
    {
        $cases = HealthCase::query()->where('farm_id', $farm->id)->where('opened_at', '<=', $to->endOfDay())->with('diagnoses')->orderBy('opened_at')->get();
        $main = $cases->mapWithKeys(fn (HealthCase $c) => [$c->id => $this->health->mainCondition($c) ?? HealthReports::UNDIAGNOSED]);
        $inPeriod = $cases->filter(fn (HealthCase $c) => $c->opened_at->gte($from->startOfDay()));
        $names = $this->health->conditionNames($farm->organization_id, $main->values());
        $name = fn (string $id) => $id === HealthReports::UNDIAGNOSED ? __('web.health_reports.undiagnosed') : ($names[$id] ?? '—');
        $counts = $inPeriod->countBy(fn (HealthCase $c) => $main[$c->id])->sortDesc();

        $limit = $this->health->spreadLimit($farm);
        $conditions = array_values(array_intersect($conditions, $counts->keys()->all()));
        // One at first, so the map shows one disease moving.
        $conditions = $conditions ?: $counts->keys()->reject(fn ($id) => $id === HealthReports::UNDIAGNOSED)->take(min($limit ?? 1, 1))->values()->all();
        $chosen = $cases->filter(fn (HealthCase $c) => in_array($main[$c->id], $conditions, true));

        return [
            'from' => $from->toDateString(), 'to' => $to->toDateString(), 'distance' => $distance, 'distances' => self::DISTANCES,
            'limit' => $limit, 'conditions' => $conditions,
            'options' => $counts->map(fn (int $n, string $id) => ['id' => $id, 'name' => $name($id), 'cases' => $n])->values()->all(),
            'spread' => $this->health->spread($farm, $conditions, $from, $to),
            'map' => $advanced ? $this->map($farm, $chosen->filter(fn (HealthCase $c) => $c->opened_at->gte($from->startOfDay()) || $c->closed_at === null), $distance) : null,
            'treatments' => $advanced ? $this->treatments($cases, $main, $name) : null,
        ];
    }

    /** @param array<string, mixed> $data */
    public function table(array $data): ReportTable
    {
        if ($data['treatments'] === null) {
            return new ReportTable(__('web.analytics.disease.spread'), [
                ['label' => __('web.analytics.disease.week'), 'type' => 'text'],
                ...array_map(fn (array $s) => ['label' => $s['name'], 'type' => 'number'], $data['spread']['series']),
            ], array_map(fn (string $week, int $i) => [$week, ...array_map(fn (array $s) => $s['cases'][$i], $data['spread']['series'])],
                $data['spread']['weeks'], array_keys($data['spread']['weeks'])));
        }

        return new ReportTable(__('web.analytics.disease.treatments'), [
            ['label' => __('web.analytics.disease.disease'), 'type' => 'text'], ['label' => __('web.analytics.disease.treatment'), 'type' => 'text'],
            ['label' => __('web.analytics.disease.closed'), 'type' => 'number'], ['label' => __('web.analytics.disease.recovered'), 'type' => 'number'],
            ['label' => __('web.analytics.disease.lost'), 'type' => 'number'], ['label' => __('web.analytics.disease.came_back'), 'type' => 'number'],
            ['label' => __('web.analytics.disease.days'), 'type' => 'number'],
        ], array_map(fn (array $t) => [$t['condition'], $t['treatment'] ?? __('web.analytics.disease.no_treatment'), $t['closed'], $t['recovered'], $t['lost'], $t['came_back'], $t['days']], $data['treatments']),
            [__('web.analytics.disease.treatments_how', ['days' => self::RETURN_DAYS])]);
    }

    /**
     * Sick trees with the week they were reported, healthy trees near those still sick, and the areas around them.
     *
     * @param  Collection<int, HealthCase>  $cases
     * @return array<string, mixed>
     */
    private function map(Farm $farm, Collection $cases, int $distance): array
    {
        $open = $cases->whereNull('closed_at');
        $sick = DB::table('health_case_plants as cp')->join('plants as p', 'p.id', '=', 'cp.plant_id')->join('health_cases as c', 'c.id', '=', 'cp.health_case_id')
            ->whereIn('cp.health_case_id', $cases->modelKeys())->whereNull('p.deleted_at')->whereNotNull('p.location')->orderBy('c.opened_at')
            ->selectRaw('p.id, p.tag_code, p.land_unit_id, c.opened_at, c.closed_at, ST_X(p.location) AS lon, ST_Y(p.location) AS lat')->limit(5000)->get();

        $risk = $open->isEmpty() ? collect() : collect(DB::select(<<<'SQL'
            WITH sick AS (
                SELECT DISTINCT p.id, p.location, p.crop_id FROM health_case_plants cp JOIN plants p ON p.id = cp.plant_id
                WHERE cp.health_case_id = ANY(?::uuid[]) AND p.location IS NOT NULL AND p.deleted_at IS NULL
            )
            SELECT p.id, p.tag_code, p.land_unit_id, ST_X(p.location) AS lon, ST_Y(p.location) AS lat, near.metres
            FROM plants p CROSS JOIN LATERAL (
                SELECT MIN(ST_Distance(s.location::geography, p.location::geography)) AS metres FROM sick s
                WHERE s.crop_id IS NOT DISTINCT FROM p.crop_id AND ST_DWithin(s.location::geography, p.location::geography, ?)
            ) near
            WHERE p.farm_id = ? AND p.deleted_at IS NULL AND p.location IS NOT NULL AND p.status NOT IN ('dead', 'removed')
              AND near.metres IS NOT NULL AND p.id NOT IN (SELECT id FROM sick)
            ORDER BY near.metres LIMIT 5000
            SQL, ['{'.implode(',', $open->modelKeys()).'}', $distance, $farm->id]));

        $units = LandUnit::query()->where('farm_id', $farm->id)->get()->keyBy('id');
        // A plain collection: with no areas, map() would keep it a model collection, whose only() expects ids.
        $shapes = $units->toBase()->map(fn (LandUnit $u) => ['name' => $u->name, 'geometry' => $this->presenter->geometry($u->geometry)])
            ->filter(fn (array $s) => in_array($s['geometry']['type'] ?? null, ['Polygon', 'MultiPolygon'], true));
        // Only the areas involved, unless a case is for an area without marked trees.
        $involved = $sick->pluck('land_unit_id')->concat($risk->pluck('land_unit_id'))->concat($cases->pluck('land_unit_id'))->filter()->unique();

        return [
            'shapes' => $shapes->only($involved->all())->values()->all(),
            'sick' => $sick->map(fn (object $p) => [
                'id' => $p->id, 'tag' => $p->tag_code, 'on' => substr($p->opened_at, 0, 10), 'closed' => $p->closed_at !== null ? substr($p->closed_at, 0, 10) : null,
                'at' => [(float) $p->lon, (float) $p->lat], 'url' => route('farms.plants.show', [$farm->id, $p->id]),
            ])->all(),
            'risk' => $risk->map(fn (object $p) => [
                'id' => $p->id, 'tag' => $p->tag_code, 'metres' => round((float) $p->metres, 1), 'at' => [(float) $p->lon, (float) $p->lat], 'url' => route('farms.plants.show', [$farm->id, $p->id]),
            ])->all(),
            'risk_areas' => $risk->groupBy('land_unit_id')->map(fn (Collection $g, string $id) => ['name' => $units->get($id)?->name ?? '—', 'trees' => $g->count(), 'nearest' => round((float) $g->min('metres'), 1)])
                ->sortByDesc('trees')->values()->all(),
            'area_cases' => $cases->filter(fn (HealthCase $c) => $c->target->value === 'area' && $c->land_unit_id !== null)
                ->map(fn (HealthCase $c) => ['name' => $units->get($c->land_unit_id)?->name ?? '—', 'reference' => $c->reference(), 'on' => $c->opened_at->toDateString(), 'open' => $c->closed_at === null])->values()->all(),
        ];
    }

    /**
     * Closed cases by disease and by the products (or practices) of the prescription followed.
     *
     * @param  Collection<int, HealthCase>  $cases
     * @param  Collection<string, string>  $main  case => disease
     * @return list<array<string, mixed>>
     */
    private function treatments(Collection $cases, Collection $main, callable $name): array
    {
        $closed = $cases->filter(fn (HealthCase $c) => $c->closed_at !== null && $c->outcome !== CaseOutcome::NotAProblem && $main[$c->id] !== HealthReports::UNDIAGNOSED);
        if ($closed->isEmpty()) {
            return [];
        }
        // What was really applied; a prescription nobody carried out is not a treatment.
        $used = DB::table('prescriptions as p')->join('prescription_applications as a', 'a.prescription_id', '=', 'p.id')
            ->join('prescription_lines as l', 'l.prescription_id', '=', 'p.id')
            ->whereIn('p.health_case_id', $closed->modelKeys())->where('a.status', 'done')->whereNull('p.deleted_at')
            ->orderBy('l.name')->distinct()->get(['p.health_case_id', 'l.name'])->groupBy('health_case_id');
        $plants = DB::table('health_case_plants')->whereIn('health_case_id', $cases->modelKeys())->get()->groupBy('health_case_id')->map(fn (Collection $g) => $g->pluck('plant_id')->all());

        return $closed->groupBy(fn (HealthCase $c) => $main[$c->id].'|'.$used->get($c->id, collect())->pluck('name')->implode(' + '))
            ->map(function (Collection $group, string $key) use ($cases, $main, $plants, $name) {
                [$condition, $treatment] = explode('|', $key, 2);
                $back = $group->filter(fn (HealthCase $c) => $cases->contains(fn (HealthCase $next) => $next->id !== $c->id && $main[$next->id] === $condition
                    && $next->opened_at->gt($c->closed_at) && $next->opened_at->lte($c->closed_at->copy()->addDays(self::RETURN_DAYS))
                    && (array_intersect($plants->get($next->id, []), $plants->get($c->id, [])) !== []
                        || ($c->land_unit_id !== null && $plants->get($c->id) === null && $next->land_unit_id === $c->land_unit_id))));

                return [
                    'condition' => $name($condition), 'treatment' => $treatment ?: null, 'closed' => $group->count(),
                    'recovered' => $group->where('outcome', CaseOutcome::Resolved)->count(), 'lost' => $group->where('outcome', CaseOutcome::PlantsLost)->count(),
                    'came_back' => $back->count(),
                    'days' => round((float) $group->map(fn (HealthCase $c) => $c->opened_at->diffInDays($c->closed_at))->median(), 1),
                    // Closed so recently that the disease may still come back.
                    'recent' => $group->filter(fn (HealthCase $c) => $c->closed_at->gt(now()->subDays(self::RETURN_DAYS)))->count(),
                ];
            })->sortBy([['condition', 'asc'], ['closed', 'desc']])->values()->all();
    }
}

<?php

namespace App\Domains\Analytics\Services;

use App\Domains\Analytics\Support\ReportTable;
use App\Domains\Analytics\Support\SeasonFact;
use App\Domains\Analytics\Support\Stats;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Harvest\Services\FruitCounter;
use App\Domains\Harvest\Services\SampleFruits;
use App\Http\Presenters\MapPresenter;
use Illuminate\Support\Collection;

/** Yield of each area against the others and its own past, and what the current season may bring. */
class YieldAnalysis
{
    /** How much each earlier season counts in the forecast, newest first. */
    private const WEIGHTS = [1.0, 0.6, 0.36, 0.22, 0.13];

    public function __construct(
        private readonly SeasonFacts $facts,
        private readonly CropCatalogue $catalogue,
        private readonly FruitCounter $counter,
        private readonly SampleFruits $samples,
        private readonly MapPresenter $presenter,
    ) {}

    /** @return array<string, mixed> */
    public function for(Farm $farm, ?string $cropId = null, ?string $periodId = null): array
    {
        $facts = $this->facts->for($farm)->filter(fn (SeasonFact $f) => $f->harvests > 0);
        $crops = $this->catalogue->byId($farm->organization_id);
        $cropIds = $facts->groupBy('cropId')->sortByDesc(fn (Collection $g) => $g->sum('kg'))->keys();
        $cropId = $cropIds->contains($cropId) ? $cropId : $cropIds->first();
        $ofCrop = $facts->where('cropId', $cropId);
        $periods = $ofCrop->unique('periodId')->sortByDesc('from')->values();
        $period = $periods->firstWhere('periodId', $periodId) ?? $periods->first();
        $rows = $ofCrop->where('periodId', $period?->periodId);
        $per = self::per($rows);
        $mean = self::rate($rows, $per);

        return [
            'crop_id' => $cropId, 'period_id' => $period?->periodId, 'per' => $per,
            'crops' => $cropIds->map(fn (string $id) => ['id' => $id, 'name' => $crops->get($id)['name'] ?? '—'])->all(),
            'periods' => $periods->map(fn (SeasonFact $f) => ['id' => $f->periodId, 'name' => $f->period])->all(),
            'mean' => $mean === null ? null : round($mean, 2),
            'in_progress' => $period !== null && $period->to >= now()->toDateString(),
            'rows' => $rows->map(fn (SeasonFact $f) => [
                'id' => $f->plotId, 'name' => $f->plot, 'kg' => round($f->kg, 1), 'harvests' => $f->harvests,
                'trees' => $f->plants ?: null, 'hectares' => $f->hectares() !== null ? round($f->hectares(), 3) : null,
                'per_tree' => $f->kgPerTree() !== null ? round($f->kgPerTree(), 2) : null,
                'per_ha' => $f->kgPerHa() !== null ? round($f->kgPerHa(), 1) : null,
                'difference' => $mean > 0 && self::value($f, $per) !== null ? round((self::value($f, $per) - $mean) / $mean * 100, 1) : null,
            ])->sortByDesc(fn (array $r) => $r['difference'] ?? -INF)->values()->all(),
            'shapes' => $this->shapes($farm, $rows->pluck('plotId')->all()),
            'trend' => $periods->reverse()->map(function (SeasonFact $p) use ($ofCrop, $per) {
                $season = $ofCrop->where('periodId', $p->periodId);
                $rate = self::rate($season, $per);

                return ['name' => $p->period, 'kg' => round((float) $season->sum('kg'), 1), 'rate' => $rate === null ? null : round($rate, 2)];
            })->values()->all(),
            'forecast' => $cropId === null ? null : $this->forecast($farm, $cropId, $ofCrop),
        ];
    }

    /** @param array<string, mixed> $data */
    public function table(array $data): ReportTable
    {
        return new ReportTable(
            collect([__('web.analytics.tabs.yield'), collect($data['crops'])->firstWhere('id', $data['crop_id'])['name'] ?? null, collect($data['periods'])->firstWhere('id', $data['period_id'])['name'] ?? null])->filter()->implode(' · '),
            [
                ['label' => __('web.analytics.area'), 'type' => 'text'], ['label' => __('web.analytics.harvested_kg'), 'type' => 'number'],
                ['label' => __('web.analytics.trees'), 'type' => 'number'], ['label' => __('web.analytics.units.kg_tree'), 'type' => 'number'],
                ['label' => __('web.analytics.hectares'), 'type' => 'number'], ['label' => __('web.analytics.units.kg_ha'), 'type' => 'number'],
                ['label' => __('web.analytics.yield.against_mean'), 'type' => 'percent'],
            ],
            array_map(fn (array $r) => [$r['name'], $r['kg'], $r['trees'], $r['per_tree'], $r['hectares'], $r['per_ha'], $r['difference']], $data['rows']),
        );
    }

    /**
     * The current season's harvest by area: from the latest fruit count and the average weight of
     * measured fruit when there are both, else from the area's earlier seasons, newest counting most.
     *
     * @param  Collection<int, SeasonFact>  $facts  harvested seasons of the crop
     * @return array{period: string, error: float|null, tested: int, rows: list<array<string, mixed>>}
     */
    private function forecast(Farm $farm, string $cropId, Collection $facts): array
    {
        $today = now($farm->timezone ?: config('app.timezone'))->toDateString();
        $current = $this->facts->periodFor($farm, $today);
        $weight = $this->samples->averageWeight($farm, $cropId);
        $plots = $this->facts->for($farm)->where('cropId', $cropId)->pluck('plotId')->unique();
        $units = LandUnit::query()->where('farm_id', $farm->id)->whereIn('id', $plots)->get()->keyBy('id');

        $errors = $rows = [];
        foreach ($units->sortBy('name') as $id => $unit) {
            $own = $facts->where('plotId', $id);
            $past = $own->filter(fn (SeasonFact $f) => $f->to < $current['from'])->sortByDesc('from')->values();
            // How far the same method would have been off in each season that is over.
            for ($i = 0; $i < $past->count() - 1; $i++) {
                $guess = self::weighted($past->slice($i + 1)->map(fn (SeasonFact $f) => $f->kg)->values()->all());
                if ($past[$i]->kg > 0) {
                    $errors[] = abs($guess - $past[$i]->kg) / $past[$i]->kg;
                }
            }
            $picked = (float) $own->where('periodId', $current['id'])->sum('kg');
            $count = $weight !== null && FruitCounter::countable($cropId) ? $this->counter->estimateFor($unit, $cropId) : null;
            $counted = $count?->counted_on->toDateString();
            if ($counted !== null && $counted >= $current['from'] && $counted <= $current['to']) {
                $rows[] = [
                    'name' => $unit->name, 'basis' => 'fruit', 'so_far' => round($picked, 1), 'fruit' => $count->estimated_total, 'counted_on' => $counted, 'weight_g' => $weight,
                    'kg' => round($count->estimated_total * $weight / 1000 + $this->facts->pickedBetween($farm, $id, $cropId, $current['from'], $counted), 1),
                    'seasons' => null,
                ];
            } elseif ($past->isNotEmpty()) {
                $rows[] = [
                    'name' => $unit->name, 'basis' => 'seasons', 'so_far' => round($picked, 1), 'fruit' => null, 'counted_on' => null, 'weight_g' => null,
                    'kg' => round(self::weighted($past->map(fn (SeasonFact $f) => $f->kg)->all()), 1), 'seasons' => min(count(self::WEIGHTS), $past->count()),
                ];
            }
        }
        $error = Stats::mean($errors);

        return [
            'period' => $current['name'], 'error' => $error === null ? null : round($error * 100), 'tested' => count($errors),
            'rows' => array_map(function (array $r) use ($error) {
                // The usual error of the method is the range shown; without tested seasons there is none.
                $range = $r['basis'] === 'seasons' && $error !== null ? [round(max($r['so_far'], $r['kg'] * (1 - $error)), 1), round(max($r['so_far'], $r['kg'] * (1 + $error)), 1)] : null;

                return [...$r, 'kg' => max($r['kg'], $r['so_far']), 'low' => $range[0] ?? null, 'high' => $range[1] ?? null];
            }, $rows),
        ];
    }

    /** @param list<float> $values  newest first */
    private static function weighted(array $values): float
    {
        $values = array_slice($values, 0, count(self::WEIGHTS));
        $weights = array_slice(self::WEIGHTS, 0, count($values));

        return array_sum(array_map(fn (float $v, float $w) => $v * $w, $values, $weights)) / array_sum($weights);
    }

    /**
     * Whether areas are compared by tree or by hectare: by tree when every area has trees.
     *
     * @param  Collection<int, SeasonFact>  $rows
     */
    public static function per(Collection $rows): string
    {
        return $rows->every(fn (SeasonFact $f) => $f->plants > 0) || $rows->every(fn (SeasonFact $f) => $f->hectares() === null) ? 'tree' : 'ha';
    }

    public static function value(SeasonFact $fact, string $per): ?float
    {
        return $per === 'tree' ? $fact->kgPerTree() : $fact->kgPerHa();
    }

    /**
     * Yield of several areas together.
     *
     * @param  Collection<int, SeasonFact>  $rows
     */
    public static function rate(Collection $rows, string $per): ?float
    {
        $rows = $rows->filter(fn (SeasonFact $f) => self::value($f, $per) !== null);
        $size = $rows->sum(fn (SeasonFact $f) => $per === 'tree' ? $f->plants : $f->hectares());

        return $size > 0 ? $rows->sum('kg') / $size : null;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array<string, mixed>> area => GeoJSON
     */
    private function shapes(Farm $farm, array $ids): array
    {
        return LandUnit::query()->where('farm_id', $farm->id)->whereIn('id', $ids)->get()
            ->mapWithKeys(fn (LandUnit $u) => [$u->id => $this->presenter->geometry($u->geometry)])
            ->filter(fn (?array $g) => in_array($g['type'] ?? null, ['Polygon', 'MultiPolygon'], true))->all();
    }
}

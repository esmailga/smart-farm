<?php

namespace App\Domains\Analytics\Services;

use App\Domains\Analytics\Support\ReportTable;
use App\Domains\Analytics\Support\SeasonFact;
use App\Domains\Analytics\Support\Stats;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use Illuminate\Support\Collection;

/** Yield next to the season's weather, the water given and the satellite greenness. */
class GrowingConditions
{
    public const WEATHER = ['rain', 'gdd', 'heat_days', 'frost_nights', 'chill_hours'];

    public function __construct(
        private readonly SeasonFacts $facts,
        private readonly CropCatalogue $catalogue,
    ) {}

    /** @return array<string, mixed> */
    public function for(Farm $farm, ?string $cropId = null, bool $weather = true, bool $water = true, bool $imagery = true): array
    {
        $facts = $this->facts->for($farm)->filter(fn (SeasonFact $f) => $f->harvests > 0);
        $crops = $this->catalogue->byId($farm->organization_id);
        $cropIds = $facts->groupBy('cropId')->sortByDesc(fn (Collection $g) => $g->sum('kg'))->keys();
        $cropId = $cropIds->contains($cropId) ? $cropId : $cropIds->first();
        $rows = $facts->where('cropId', $cropId);
        $per = YieldAnalysis::per($rows);

        $seasons = $rows->groupBy('periodId')->map(function (Collection $g) use ($per, $weather) {
            $rate = YieldAnalysis::rate($g, $per);
            // The weather until the last area was picked.
            $w = $weather ? $g->sortByDesc('lastHarvest')->first()->weather : null;

            return ['name' => $g->first()->period, 'from' => $g->first()->from, 'rate' => $rate === null ? null : round($rate, 2), 'weather' => $w];
        })->sortBy('from')->values();
        $measured = $seasons->filter(fn (array $s) => $s['weather'] !== null && $s['rate'] !== null);

        return [
            'crop_id' => $cropId, 'per' => $per,
            'crops' => $cropIds->map(fn (string $id) => ['id' => $id, 'name' => $crops->get($id)['name'] ?? '—'])->all(),
            'shows' => ['weather' => $weather, 'water' => $water, 'imagery' => $imagery],
            'seasons' => $seasons->all(),
            'weather_links' => $weather ? collect(self::WEATHER)->map(fn (string $key) => [
                'key' => $key, ...(self::link($measured->map(fn (array $s) => [(float) $s['weather'][$key], $s['rate']])->values()->all())),
            ])->all() : [],
            'measured_seasons' => $measured->count(),
            'water' => $water ? $rows->filter(fn (SeasonFact $f) => $f->waterings > 0)->sortByDesc('from')->map(fn (SeasonFact $f) => [
                'name' => $f->plot, 'period' => $f->period, 'm3' => round($f->waterL / 1000, 1),
                'mm' => $f->areaM2 > 0 ? round($f->waterL / $f->areaM2, 1) : null,
                'kg_per_m3' => $f->kgPerM3() !== null ? round($f->kgPerM3(), 2) : null, 'unmeasured' => $f->unmeasuredWaterings,
            ])->values()->all() : [],
            'imagery' => $imagery ? $this->imagery($rows, $per) : null,
        ];
    }

    /** @param array<string, mixed> $data */
    public function table(array $data): ReportTable
    {
        $weather = $data['shows']['weather'];

        return new ReportTable(
            __('web.analytics.tabs.conditions').' · '.(collect($data['crops'])->firstWhere('id', $data['crop_id'])['name'] ?? '—'),
            [
                ['label' => __('web.analytics.season'), 'type' => 'text'], ['label' => __('web.analytics.units.'.($data['per'] === 'tree' ? 'kg_tree' : 'kg_ha')), 'type' => 'number'],
                ...($weather ? array_map(fn (string $k) => ['label' => __("web.analytics.conditions.{$k}"), 'type' => 'number'], self::WEATHER) : []),
            ],
            array_map(fn (array $s) => [$s['name'], $s['rate'], ...($weather ? array_map(fn (string $k) => $s['weather'][$k] ?? null, self::WEATHER) : [])], $data['seasons']),
            [__('web.analytics.conditions.how')],
        );
    }

    /**
     * Greenness and yield of each area, both as a percentage of the season's average, so seasons can be put together.
     *
     * @param  Collection<int, SeasonFact>  $rows
     * @return array{points: list<array{name: string, period: string, ndvi: float, x: float, y: float}>, r: float|null, p: float|null, n: int}
     */
    private function imagery(Collection $rows, string $per): array
    {
        $points = [];
        foreach ($rows->filter(fn (SeasonFact $f) => $f->ndvi !== null && YieldAnalysis::value($f, $per) !== null)->groupBy('periodId') as $season) {
            $ndvi = (float) $season->avg('ndvi');
            $yield = (float) $season->avg(fn (SeasonFact $f) => YieldAnalysis::value($f, $per));
            if ($season->count() < 2 || $ndvi <= 0 || $yield <= 0) {
                continue;
            }
            foreach ($season as $f) {
                $points[] = ['name' => $f->plot, 'period' => $f->period, 'ndvi' => round($f->ndvi, 3), 'x' => round($f->ndvi / $ndvi * 100, 1), 'y' => round(YieldAnalysis::value($f, $per) / $yield * 100, 1)];
            }
        }

        return ['points' => $points, ...self::link(array_map(fn (array $p) => [$p['x'], $p['y']], $points))];
    }

    /**
     * @param  list<array{0: float, 1: float}>  $pairs
     * @return array{r: float|null, p: float|null, n: int}
     */
    private static function link(array $pairs): array
    {
        $c = Stats::correlation($pairs);

        return ['r' => $c === null ? null : round($c['r'], 2), 'p' => $c === null ? null : round($c['p'], 4), 'n' => count($pairs)];
    }
}

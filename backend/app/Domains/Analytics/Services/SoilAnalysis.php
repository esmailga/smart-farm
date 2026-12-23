<?php

namespace App\Domains\Analytics\Services;

use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Enums\LabMethod;
use App\Domains\Analysis\Enums\Level;
use App\Domains\Analysis\Enums\Measurement;
use App\Domains\Analysis\Services\MeasurementRanges;
use App\Domains\Analytics\Support\ReportTable;
use App\Domains\Analytics\Support\SeasonFact;
use App\Domains\Analytics\Support\Stats;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use Illuminate\Support\Collection;

/**
 * Soil and leaf numbers next to the yield. Areas are compared inside one season, by their part
 * of that season's average, so a good year doesn't pass for good soil. Areas that share one
 * sample count as one, because the sample says nothing about the difference between them.
 */
class SoilAnalysis
{
    public function __construct(
        private readonly SeasonFacts $facts,
        private readonly CropCatalogue $catalogue,
        private readonly MeasurementRanges $ranges,
    ) {}

    /** @return array<string, mixed> */
    public function for(Farm $farm, ?string $cropId = null): array
    {
        $facts = $this->facts->for($farm)->filter(fn (SeasonFact $f) => $f->harvests > 0);
        $crops = $this->catalogue->byId($farm->organization_id);
        $cropIds = $facts->groupBy('cropId')->sortByDesc(fn (Collection $g) => $g->sum('kg'))->keys();
        $cropId = $cropIds->contains($cropId) ? $cropId : $cropIds->first();
        $rows = $facts->where('cropId', $cropId);
        $per = YieldAnalysis::per($rows);

        $measurements = [];
        foreach (self::keys() as $key => [$kind, $measurement]) {
            $tested = $rows->filter(fn (SeasonFact $f) => isset($f->tests[$key]) && YieldAnalysis::value($f, $per) !== null);
            if ($tested->isEmpty()) {
                continue;
            }
            $method = LabMethod::tryFrom($tested->first()->tests[$key]['method'] ?? '');
            $range = $this->ranges->find($kind, $measurement, $cropId, $method);
            $points = array_map(fn (array $p) => [...$p, 'level' => $range?->levelOf($p['x'])->value], self::points($tested, $key, $per));
            $measurements[] = [
                'key' => $key, 'name' => self::name($kind, $measurement), 'method' => $method?->getLabel(),
                'points' => $points,
                'link' => Stats::correlation(array_map(fn (array $p) => [$p['x'], $p['y']], $points)),
                'levels' => $range === null ? null : array_map(fn (Level $l) => self::average($points, $l), array_column(Level::cases(), null, 'value')),
            ];
        }
        // The more numbers are looked at, the more often one follows the yield by chance.
        $looked = count(array_filter(array_column($measurements, 'link')));

        return [
            'crop_id' => $cropId,
            'crops' => $cropIds->map(fn (string $id) => ['id' => $id, 'name' => $crops->get($id)['name'] ?? '—'])->all(),
            'measurements' => array_map(fn (array $m) => [
                ...$m, 'link' => $m['link'] === null ? null : ['r' => round($m['link']['r'], 2), 'p' => round(min(1.0, $m['link']['p'] * $looked), 4)],
                'sentence' => self::sentence($m['link'], count($m['points']), $looked),
            ], $measurements),
        ];
    }

    /** @param array<string, mixed> $data */
    public function table(array $data): ReportTable
    {
        return new ReportTable(
            __('web.analytics.tabs.soil').' · '.(collect($data['crops'])->firstWhere('id', $data['crop_id'])['name'] ?? '—'),
            [
                ['label' => __('web.analytics.soil.number'), 'type' => 'text'], ['label' => __('web.analytics.soil.compared'), 'type' => 'number'],
                ...array_map(fn (Level $l) => ['label' => __("web.analytics.soil.yield_{$l->value}"), 'type' => 'number'], Level::cases()),
                ['label' => __('web.analytics.soil.link'), 'type' => 'text'],
            ],
            array_map(fn (array $m) => [
                $m['name'].($m['method'] !== null ? " · {$m['method']}" : ''), count($m['points']),
                ...array_map(fn (Level $l) => $m['levels'][$l->value]['y'] ?? null, Level::cases()),
                $m['sentence'],
            ], $data['measurements']),
            [__('web.analytics.soil.levels_note'), __('web.analytics.soil.how')],
        );
    }

    /** @return array<string, array{0: AnalysisKind, 1: Measurement}> every soil and leaf number, by "soil.ph" */
    public static function keys(): array
    {
        $keys = [];
        foreach ([AnalysisKind::Soil, AnalysisKind::Leaf] as $kind) {
            foreach (Measurement::for($kind) as $measurement) {
                $keys["{$kind->value}.{$measurement->value}"] = [$kind, $measurement];
            }
        }

        return $keys;
    }

    /** Such as "Soil: Potassium (K), mg/kg". */
    public static function name(AnalysisKind $kind, Measurement $measurement): string
    {
        $unit = $measurement->unit($kind);

        return "{$kind->getLabel()}: {$measurement->getLabel()}".($unit !== null ? __('web.analytics.list_separator').$unit : '');
    }

    /**
     * One point for each sample in a season with at least two of them.
     *
     * @param  Collection<int, SeasonFact>  $tested
     * @return list<array{name: string, period: string, x: float, y: float}>
     */
    private static function points(Collection $tested, string $key, string $per): array
    {
        $points = [];
        foreach ($tested->groupBy('periodId') as $season) {
            $samples = $season->groupBy(fn (SeasonFact $f) => $f->tests[$key]['test'])
                ->map(fn (Collection $g) => ['facts' => $g, 'yield' => (float) $g->avg(fn (SeasonFact $f) => YieldAnalysis::value($f, $per))]);
            $average = (float) $samples->avg('yield');
            if ($samples->count() < 2 || $average <= 0) {
                continue;
            }
            foreach ($samples as $s) {
                $points[] = [
                    'name' => $s['facts']->pluck('plot')->implode(__('web.analytics.list_separator')), 'period' => $s['facts']->first()->period,
                    'x' => round($s['facts']->first()->tests[$key]['value'], 4), 'y' => round($s['yield'] / $average * 100, 1),
                ];
            }
        }

        return $points;
    }

    /**
     * @param  list<array{y: float, level: string|null}>  $points
     * @return array{label: string, n: int, y: float|null}
     */
    private static function average(array $points, Level $level): array
    {
        $yields = array_column(array_filter($points, fn (array $p) => $p['level'] === $level->value), 'y');

        return ['label' => $level->getLabel(), 'n' => count($yields), 'y' => $yields === [] ? null : round(Stats::mean($yields), 1)];
    }

    /** @param array{r: float, p: float, n: int}|null $link */
    private static function sentence(?array $link, int $count, int $looked): string
    {
        return match (true) {
            $count === 0 => __('web.analytics.soil.one_area'),
            $count < 5 => __('web.analytics.conditions.few_points'),
            $link === null || $link['p'] * $looked >= 0.05 => __('web.analytics.conditions.unclear', ['count' => $count]),
            default => __('web.analytics.conditions.'.(abs($link['r']) >= 0.7 ? 'strong' : 'some').'_'.($link['r'] > 0 ? 'more' : 'less'), ['count' => $count]),
        };
    }
}

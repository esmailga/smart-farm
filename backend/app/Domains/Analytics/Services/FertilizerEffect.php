<?php

namespace App\Domains\Analytics\Services;

use App\Domains\Analytics\Support\ReportTable;
use App\Domains\Analytics\Support\SeasonFact;
use App\Domains\Analytics\Support\Stats;
use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Models\Farm;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Areas that got a fertilizer against areas that did not, in the same seasons.
 *
 * A fertilizer counts towards a harvest when it was given after the area's harvest before
 * (at most a year earlier) and up to the season's last harvest. Seasons are compared with
 * themselves, so a good year doesn't pass for a good fertilizer.
 *
 * Every farm compares the harvest of whole areas, for the current and the previous season and
 * a few fertilizers at a time. The Advanced Analytics add-on lifts those limits and adds rows
 * and trees, other measures, the effect of the amount, and how sure the difference is.
 */
class FertilizerEffect
{
    public const METRICS = ['yield', 'health', 'fruit', 'growth'];

    public const LEVELS = ['area', 'row', 'tree'];

    /** Fertilizer given longer than this before the first harvest is not counted towards it. */
    private const MAX_DAYS = 365;

    public function __construct(
        private readonly SeasonFacts $facts,
        private readonly Entitlements $entitlements,
    ) {}

    /** @return array{products: int|null, seasons: int|null, levels: bool, advanced: bool} */
    public function limits(Farm $farm): array
    {
        return [
            'products' => $this->entitlements->limit($farm, FeatureCode::FertilizerEffectMaxProducts),
            'seasons' => $this->entitlements->limit($farm, FeatureCode::FertilizerEffectMaxSeasons),
            'levels' => $this->entitlements->enabled($farm, FeatureCode::FertilizerEffectPlantLevel),
            'advanced' => $this->entitlements->enabled($farm, FeatureCode::AnalyticsAdvanced),
        ];
    }

    /**
     * What can be chosen: crops with harvests, their seasons (newest first) and the fertilizers their areas got.
     *
     * @return array{crops: list<string>, crop_id: string|null, periods: list<array{id: string, name: string, allowed: bool}>, items: list<array{id: string, name: string}>, areas: list<array{id: string, name: string}>}
     */
    public function options(Farm $farm, ?string $cropId = null): array
    {
        $facts = $this->facts->for($farm)->filter(fn (SeasonFact $f) => $f->harvests > 0);
        $crops = $facts->groupBy('cropId')->sortByDesc(fn (Collection $g) => $g->sum('kg'))->keys()->all();
        $cropId = $cropId !== null && in_array($cropId, $crops, true) ? $cropId : ($crops[0] ?? null);
        $of = $facts->where('cropId', $cropId);
        $allowed = $this->allowedPeriods($farm, $of);
        $plots = $of->pluck('plotId')->unique();
        $given = $this->facts->fertilizers($farm)->filter(fn (array $g) => $plots->contains($g['plot']) && in_array($g['crop'], [null, $cropId], true));
        $names = DB::table('inventory_items')->whereIn('id', $given->pluck('item')->unique())->orderBy('name')->pluck('name', 'id');

        return [
            'crops' => $crops,
            'crop_id' => $cropId,
            'periods' => $of->unique('periodId')->sortByDesc('from')->map(fn (SeasonFact $f) => [
                'id' => $f->periodId, 'name' => $f->period, 'allowed' => in_array($f->periodId, $allowed, true),
            ])->values()->all(),
            // The most widely used first, so a first look compares something useful.
            'items' => $given->groupBy('item')->sortByDesc(fn (Collection $g) => $g->unique('plot')->count())
                ->map(fn (Collection $g, string $id) => ['id' => $id, 'name' => (string) ($names[$id] ?? '—')])->values()->all(),
            'areas' => $of->unique('plotId')->sortBy('plot')->map(fn (SeasonFact $f) => ['id' => $f->plotId, 'name' => $f->plot])->values()->all(),
        ];
    }

    /**
     * @param  array{crop_id?: string|null, items?: list<string>, periods?: list<string>, metric?: string|null, level?: string|null, per?: string|null, controls?: list<string>}  $input
     * @return array<string, mixed>
     */
    public function compare(Farm $farm, array $input): array
    {
        $limits = $this->limits($farm);
        $options = $this->options($farm, $input['crop_id'] ?? null);
        $allowed = array_column(array_filter($options['periods'], fn (array $p) => $p['allowed']), 'id');
        $known = array_column($options['items'], 'id');
        $metric = $input['metric'] ?? 'yield';
        $level = $input['level'] ?? 'area';
        $periods = array_values(array_unique($input['periods'] ?? [])) ?: $allowed;
        $items = array_values(array_unique($input['items'] ?? [])) ?: array_slice($known, 0, min($limits['products'] ?? 3, 3));
        $controls = $input['controls'] ?? [];
        $this->check($limits, $metric, $level, $items, $periods, $allowed, $controls);
        $items = array_values(array_intersect($items, $known));

        $facts = $this->facts->for($farm, $level !== 'area');
        $rows = $facts->filter(fn (SeasonFact $f) => $f->cropId === $options['crop_id'] && $f->harvests > 0 && in_array($f->periodId, $periods, true));
        // Fruit, satellite and health figures belong to the whole area even when it is only looked at by row.
        $sizes = ['ha' => $rows->every(fn (SeasonFact $f) => $f->hectares() !== null), 'tree' => $rows->every(fn (SeasonFact $f) => $f->plants > 0)];
        $per = match (true) {
            $metric !== 'yield' => null,
            $level === 'tree' => 'tree',
            ($sizes[$input['per'] ?? ''] ?? false) => $input['per'],
            $sizes['tree'] => 'tree',
            $sizes['ha'] => 'ha',
            default => $rows->filter(fn (SeasonFact $f) => $f->plants > 0)->count() >= $rows->filter(fn (SeasonFact $f) => $f->hectares() !== null)->count() ? 'tree' : 'ha',
        };

        $given = $this->facts->fertilizers($farm, $level !== 'area')
            ->filter(fn (array $g) => in_array($g['crop'], [null, $options['crop_id']], true))->groupBy('plot');
        $trees = $level === 'tree' ? $this->treeYields($farm, $rows) : [];

        $points = $skipped = [];
        foreach ($rows as $fact) {
            $value = $level === 'tree' ? Stats::mean(array_values($trees[$fact->periodId.'|'.$fact->plotId] ?? [])) : $this->value($fact, $metric, $per);
            if ($value === null) {
                $skipped[$fact->plotId] = $fact->plot;

                continue;
            }
            $points[] = [
                'period' => $fact->periodId, 'plot' => $fact->plotId, 'name' => $fact->plot, 'value' => $value,
                'trees' => array_values(array_map(fn (float $kg) => round($kg, 2), $trees[$fact->periodId.'|'.$fact->plotId] ?? [])),
                'amounts' => $this->amounts($fact, $facts, $given->get($fact->plotId, collect()), $per),
            ];
        }

        $names = array_column($options['items'], 'name', 'id');
        $periodNames = array_column($options['periods'], 'name', 'id');
        $higherIsBetter = $metric !== 'health';

        return [
            'crop_id' => $options['crop_id'], 'metric' => $metric, 'level' => $level, 'per' => $per, 'per_options' => array_keys(array_filter($sizes)),
            'items' => $items, 'periods' => $periods, 'controls' => $controls,
            'higher_is_better' => $higherIsBetter,
            'in_progress' => $rows->contains(fn (SeasonFact $f) => $f->to >= now()->toDateString()),
            'skipped' => array_values($skipped),
            'results' => array_map(fn (string $item) => [
                'id' => $item, 'name' => $names[$item],
                ...$this->result($item, $points, $periodNames, $limits['advanced'], $controls, $names),
            ], $items),
        ];
    }

    /** @param array<string, mixed> $comparison */
    public function table(array $comparison): ReportTable
    {
        $unit = self::unit($comparison['metric'], $comparison['per']);
        $columns = [
            ['label' => __('web.analytics.fertilizer.product'), 'type' => 'text'],
            ['label' => __('web.analytics.season'), 'type' => 'text'],
            ['label' => __('web.analytics.fertilizer.areas_with'), 'type' => 'number'],
            ['label' => __('web.analytics.fertilizer.areas_without'), 'type' => 'number'],
            ['label' => __('web.analytics.fertilizer.mean_with').' ('.$unit.')', 'type' => 'number'],
            ['label' => __('web.analytics.fertilizer.mean_without').' ('.$unit.')', 'type' => 'number'],
            ['label' => __('web.analytics.fertilizer.difference').' ('.$unit.')', 'type' => 'number'],
        ];
        $rows = $notes = [];
        foreach ($comparison['results'] as $r) {
            foreach ($r['seasons'] as $s) {
                $rows[] = [$r['name'], $s['name'], $s['with_n'], $s['without_n'], $s['with'], $s['without'], $s['with'] !== null && $s['without'] !== null ? round($s['with'] - $s['without'], 2) : null];
            }
            $notes[] = $r['name'].': '.self::sentence($r, $unit);
        }

        return new ReportTable(__('web.analytics.tabs.fertilizer'), $columns, $rows, [...$notes, __('web.analytics.fertilizer.how')]);
    }

    public static function unit(string $metric, ?string $per): string
    {
        return __('web.analytics.units.'.match ($metric) {
            'yield' => $per === 'tree' ? 'kg_tree' : 'kg_ha',
            'health' => 'cases_100',
            'fruit' => 'fruit_tree',
            default => 'ndvi',
        });
    }

    /** @param array<string, mixed> $r */
    public static function sentence(array $r, string $unit): string
    {
        if ($r['problem'] !== null) {
            return __('web.analytics.fertilizer.problem.'.$r['problem'], ['other' => $r['mixed_with'] ?? '']);
        }
        $text = __('web.analytics.fertilizer.'.($r['difference'] >= 0 ? 'more' : 'less').($r['percent'] === null ? '_plain' : ''), [
            'value' => self::number(abs($r['difference'])), 'unit' => $unit,
            'percent' => self::number(abs($r['percent'] ?? 0), 0),
        ]);
        if ($r['confidence'] !== null) {
            $text .= ' '.__('web.analytics.fertilizer.confidence.'.$r['confidence']);
        }

        return $text;
    }

    private static function number(float $value, int $decimals = 2): string
    {
        return rtrim(rtrim(number_format($value, $decimals, '.', ','), '0'), '.') ?: '0';
    }

    /**
     * On a package with a season limit: the current season and the ones just before it.
     *
     * @param  Collection<int, SeasonFact>  $facts  of the chosen crop
     * @return list<string>
     */
    private function allowedPeriods(Farm $farm, Collection $facts): array
    {
        $periods = $facts->unique('periodId')->sortByDesc('from');
        $limit = $this->limits($farm)['seasons'];
        if ($limit === null) {
            return $periods->pluck('periodId')->all();
        }
        $current = $this->facts->periodFor($farm, now($farm->timezone ?: config('app.timezone'))->toDateString());

        return [
            ...$periods->filter(fn (SeasonFact $f) => $f->from >= $current['from'])->pluck('periodId')->take($limit),
            ...$periods->filter(fn (SeasonFact $f) => $f->from < $current['from'])->pluck('periodId')->take(max(0, $limit - 1)),
        ];
    }

    /**
     * @param  array{products: int|null, seasons: int|null, levels: bool, advanced: bool}  $limits
     * @param  list<string>  $items
     * @param  list<string>  $periods
     * @param  list<string>  $allowed
     * @param  list<string>  $controls
     */
    private function check(array $limits, string $metric, string $level, array $items, array $periods, array $allowed, array $controls): void
    {
        $errors = [];
        if ($limits['products'] !== null && count($items) > $limits['products']) {
            $errors['items'] = __('web.analytics.limit.products', ['count' => $limits['products']]);
        }
        if (array_diff($periods, $allowed) !== []) {
            $errors['periods'] = $limits['seasons'] === null ? __('web.analytics.limit.unknown_season') : __('web.analytics.limit.seasons', ['count' => $limits['seasons']]);
        }
        if ($level !== 'area' && ! $limits['levels']) {
            $errors['level'] = __('web.analytics.limit.level');
        }
        if (($metric !== 'yield' || $controls !== []) && ! $limits['advanced']) {
            $errors['metric'] = __('web.analytics.limit.addon');
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function value(SeasonFact $fact, string $metric, ?string $per): ?float
    {
        return match ($metric) {
            'health' => $fact->casesPer100(),
            'fruit' => $fact->fruitPerTree,
            'growth' => $fact->ndvi,
            default => $per === 'tree' ? $fact->kgPerTree() : $fact->kgPerHa(),
        };
    }

    /**
     * How much of each fertilizer counts towards this harvest, per hectare or per tree.
     *
     * @param  Collection<int, SeasonFact>  $facts
     * @param  Collection<int, array{item: string, on: string, quantity: float, unit: string}>  $given  to this area
     * @return array<string, array{amount: float|null, unit: string}>
     */
    private function amounts(SeasonFact $fact, Collection $facts, Collection $given, ?string $per): array
    {
        $before = $facts->filter(fn (SeasonFact $f) => $f->plotId === $fact->plotId && $f->lastHarvest !== null && $f->lastHarvest < $fact->firstHarvest)->max('lastHarvest');
        $earliest = CarbonImmutable::parse($fact->firstHarvest)->subDays(self::MAX_DAYS)->toDateString();
        $from = $before !== null ? max($earliest, CarbonImmutable::parse($before)->addDay()->toDateString()) : $earliest;
        $size = $per === 'tree' || $fact->hectares() === null ? ($fact->plants ?: null) : $fact->hectares();

        return $given->filter(fn (array $g) => $g['on'] >= $from && $g['on'] <= $fact->lastHarvest)->groupBy('item')
            ->map(fn (Collection $g) => ['amount' => $size === null ? null : $g->sum('quantity') / $size, 'unit' => $g->first()['unit'].($size === $fact->plants ? '_tree' : '_ha')])->all();
    }

    /**
     * Kg picked from each tree, where harvests were recorded by tree.
     *
     * @param  Collection<int, SeasonFact>  $rows
     * @return array<string, array<string, float>> "period|area" => tree => kg
     */
    private function treeYields(Farm $farm, Collection $rows): array
    {
        $picked = DB::select(<<<'SQL'
            SELECT hp.plant_id, p.land_unit_id, h.crop_id, h.season_id, h.harvested_on,
                   (SELECT COALESCE(SUM(l.quantity_base), 0) FROM harvest_lots l WHERE l.harvest_id = h.id)
                     / COUNT(*) OVER (PARTITION BY h.id) AS kg
            FROM harvests h JOIN harvest_plants hp ON hp.harvest_id = h.id JOIN plants p ON p.id = hp.plant_id
            WHERE h.farm_id = ? AND h.deleted_at IS NULL AND h.cancelled_at IS NULL
            SQL, [$farm->id]);
        $known = $rows->keyBy(fn (SeasonFact $f) => $f->periodId.'|'.$f->plotId);
        $crop = $rows->first()?->cropId;
        $yields = [];
        foreach ($picked as $p) {
            $period = $p->season_id ?? $this->facts->periodFor($farm, substr((string) $p->harvested_on, 0, 10))['id'];
            $key = $period.'|'.$p->land_unit_id;
            if ($p->crop_id === $crop && $known->has($key)) {
                $yields[$key][$p->plant_id] = ($yields[$key][$p->plant_id] ?? 0.0) + (float) $p->kg;
            }
        }

        return $yields;
    }

    /**
     * @param  list<array{period: string, plot: string, name: string, value: float, trees: list<float>, amounts: array<string, array{amount: float|null, unit: string}>}>  $points
     * @param  array<string, string>  $periodNames
     * @param  list<string>  $controls
     * @param  array<string, string>  $names
     * @return array<string, mixed>
     */
    private function result(string $item, array $points, array $periodNames, bool $advanced, array $controls, array $names): array
    {
        $all = array_map(fn (array $p) => [...$p, 'given' => isset($p['amounts'][$item]), 'amount' => $p['amounts'][$item]['amount'] ?? 0.0], $points);
        // With chosen comparison areas, other areas without the fertilizer are left out.
        $all = array_values(array_filter($all, fn (array $p) => $p['given'] || $controls === [] || in_array($p['plot'], $controls, true)));

        $seasons = [];
        foreach (collect($all)->groupBy('period')->sortKeysUsing(fn ($a, $b) => array_search($a, array_keys($periodNames), true) <=> array_search($b, array_keys($periodNames), true)) as $period => $group) {
            $with = $group->where('given', true)->pluck('value')->all();
            $without = $group->where('given', false)->pluck('value')->all();
            $seasons[] = [
                'id' => $period, 'name' => $periodNames[$period] ?? '—',
                'with' => self::rounded(Stats::mean($with)), 'without' => self::rounded(Stats::mean($without)),
                'with_n' => count($with), 'without_n' => count($without),
                'areas' => $group->sortByDesc('value')->map(fn (array $p) => [
                    'name' => $p['name'], 'value' => round($p['value'], 3), 'given' => $p['given'], 'amount' => $p['given'] && $p['amount'] !== null ? round($p['amount'], 3) : null,
                    'trees' => $p['trees'],
                ])->values()->all(),
            ];
        }

        $effect = Stats::effectWithin(array_map(fn (array $p) => ['group' => $p['period'], 'x' => $p['given'] ? 1.0 : 0.0, 'y' => $p['value']], $all));
        $compared = array_filter($seasons, fn (array $s) => $s['with_n'] > 0 && $s['without_n'] > 0);
        // The level to compare against: the areas without it, in the seasons that have both.
        $base = $compared === [] ? null : array_sum(array_map(fn (array $s) => $s['without'] * $s['without_n'], $compared)) / array_sum(array_column($compared, 'without_n'));
        $given = array_filter($all, fn (array $p) => $p['given']);
        $mixed = $effect === null ? null : $this->alwaysTogether($item, $all, $names);
        $dose = null;
        if ($advanced && count($given) >= 3 && ! in_array(null, array_column($given, 'amount'), true) && count($all) >= 5) {
            $unit = reset($given)['amounts'][$item]['unit'];
            $slope = Stats::effectWithin(array_map(fn (array $p) => ['group' => $p['period'], 'x' => (float) $p['amount'], 'y' => $p['value']], array_values($given)));
            $dose = $slope === null ? null : ['unit' => $unit, 'slope' => round($slope['effect'], 4), 'p' => $slope['p'] !== null ? round($slope['p'], 4) : null, 'n' => $slope['n']];
        }

        return [
            'problem' => match (true) {
                $given === [] => 'not_given',
                $effect === null => 'all_given',
                default => null,
            },
            'mixed_with' => $mixed,
            'difference' => $effect !== null ? round($effect['effect'], 3) : null,
            'percent' => $effect !== null && $base > 0 ? round($effect['effect'] / $base * 100, 1) : null,
            'with_n' => count($given), 'without_n' => count($all) - count($given),
            'few' => $effect !== null && $effect['n'] < 6,
            'low' => $advanced && $effect !== null && $effect['low'] !== null ? round($effect['low'], 3) : null,
            'high' => $advanced && $effect !== null && $effect['high'] !== null ? round($effect['high'], 3) : null,
            'p' => $advanced && $effect !== null && $effect['p'] !== null ? round($effect['p'], 4) : null,
            'confidence' => match (true) {
                ! $advanced || $effect === null => null,
                $effect['p'] === null || $effect['n'] < 6 => 'few',
                $effect['p'] < 0.05 => 'clear',
                default => 'chance',
            },
            'dose' => $dose,
            'seasons' => $seasons,
        ];
    }

    /**
     * Another fertilizer that was given to exactly the same areas, so their effects can't be told apart.
     *
     * @param  list<array<string, mixed>>  $points
     * @param  array<string, string>  $names
     */
    private function alwaysTogether(string $item, array $points, array $names): ?string
    {
        $same = [];
        foreach ($names as $other => $name) {
            if ($other !== $item && collect($points)->every(fn (array $p) => isset($p['amounts'][$other]) === $p['given'])) {
                $same[] = $name;
            }
        }

        return $same === [] ? null : implode(__('web.analytics.list_separator'), $same);
    }

    private static function rounded(?float $value): ?float
    {
        return $value === null ? null : round($value, 3);
    }
}

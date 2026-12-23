<?php

namespace App\Domains\Analytics\Services;

use App\Domains\Access\Enums\Permission;
use App\Domains\Analytics\Support\ReportTable;
use App\Domains\Analytics\Support\SeasonFact;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use App\Models\User;
use Illuminate\Support\Collection;

/** Reports people put together: what each row stands for, and the figures to show. */
class ReportBuilder
{
    public const GROUPS = ['season', 'crop', 'area', 'season_crop', 'season_area'];

    public const SCHEDULES = ['weekly', 'monthly'];

    /** Figures and what a person needs to see them. */
    private const MEASURES = [
        'kg' => Permission::HarvestsView, 'harvests' => Permission::HarvestsView,
        'kg_tree' => Permission::HarvestsView, 'kg_ha' => Permission::HarvestsView,
        'trees' => Permission::HarvestsView, 'fruit_tree' => Permission::FruitView,
        'cost' => Permission::CostsView, 'cost_kg' => Permission::CostsView, 'revenue' => Permission::CostsView, 'profit' => Permission::CostsView,
        'water_m3' => Permission::IrrigationView, 'kg_m3' => Permission::IrrigationView,
        'cases' => Permission::HealthCasesView, 'cases_100' => Permission::HealthCasesView,
        'rain' => Permission::WeatherView, 'gdd' => Permission::WeatherView, 'heat_days' => Permission::WeatherView, 'frost_nights' => Permission::WeatherView,
        'ndvi' => Permission::ImageryView,
    ];

    private const MONEY = ['cost', 'cost_kg', 'revenue', 'profit'];

    public function __construct(
        private readonly SeasonFacts $facts,
        private readonly CropCatalogue $catalogue,
        private readonly AnalyticsAccess $access,
    ) {}

    /** @return list<string> */
    public static function measures(): array
    {
        return array_keys(self::needs());
    }

    /** The figure's name, with its unit. */
    public static function label(string $measure): string
    {
        $tested = SoilAnalysis::keys()[$measure] ?? null;

        return $tested !== null ? SoilAnalysis::name(...$tested) : __("web.analytics.measures.{$measure}");
    }

    /** @return array<string, Permission> */
    private static function needs(): array
    {
        return [...self::MEASURES, ...array_map(fn () => Permission::LabTestsView, SoilAnalysis::keys())];
    }

    /** @return list<string> figures this person may see on the farm */
    public function measuresFor(User $user, Farm $farm): array
    {
        return array_keys(array_filter(self::needs(), fn (Permission $p) => $this->access->can($user, $farm, $p)));
    }

    /** @return list<string> the same, without soil and leaf numbers the farm has no results for */
    public function offered(User $user, Farm $farm): array
    {
        $tested = $this->facts->for($farm)->flatMap(fn (SeasonFact $f) => array_keys($f->tests))->unique()->all();

        return array_values(array_filter($this->measuresFor($user, $farm), fn (string $m) => ! str_contains($m, '.') || in_array($m, $tested, true)));
    }

    /** @return array{crops: list<array{id: string, name: string}>, periods: list<array{id: string, name: string}>} */
    public function filters(Farm $farm): array
    {
        $facts = $this->facts->for($farm);
        $crops = $this->catalogue->byId($farm->organization_id);

        return [
            'crops' => $facts->pluck('cropId')->unique()->map(fn (string $id) => ['id' => $id, 'name' => $crops->get($id)['name'] ?? '—'])->values()->all(),
            'periods' => $facts->unique('periodId')->sortByDesc('from')->map(fn (SeasonFact $f) => ['id' => $f->periodId, 'name' => $f->period])->values()->all(),
        ];
    }

    /**
     * @param  list<string>  $measures
     * @param  array{crop_id?: string|null, period_id?: string|null}  $filters
     */
    public function build(Farm $farm, User $viewer, string $title, string $groupBy, array $measures, array $filters = []): ReportTable
    {
        $allowed = $this->measuresFor($viewer, $farm);
        $shown = array_values(array_intersect($measures, $allowed));
        $crops = $this->catalogue->byId($farm->organization_id);
        $facts = $this->facts->for($farm)
            ->when($filters['crop_id'] ?? null, fn (Collection $c, string $id) => $c->where('cropId', $id))
            ->when($filters['period_id'] ?? null, fn (Collection $c, string $id) => $c->where('periodId', $id));

        $parts = explode('_', $groupBy);
        $label = fn (SeasonFact $f, string $part) => match ($part) {
            'season' => $f->period, 'area' => $f->plot, default => $crops->get($f->cropId)['name'] ?? '—',
        };
        $key = fn (SeasonFact $f, string $part) => match ($part) {
            'season' => $f->periodId, 'area' => $f->plotId, default => $f->cropId,
        };
        $rows = $facts->groupBy(fn (SeasonFact $f) => implode('|', array_map(fn (string $p) => $key($f, $p), $parts)))
            ->map(fn (Collection $g) => [
                ...array_map(fn (string $p) => $label($g->first(), $p), $parts),
                ...array_map(fn (string $m) => self::measure($g, $m), $shown),
            ])->values()->all();
        $hidden = array_diff($measures, $allowed);

        return new ReportTable($title, [
            ...array_map(fn (string $p) => ['label' => __("web.analytics.{$p}"), 'type' => 'text'], $parts),
            ...array_map(fn (string $m) => ['label' => self::label($m), 'type' => in_array($m, self::MONEY, true) ? 'money' : 'number'], $shown),
        ], $rows, $hidden === [] ? [] : [__('web.analytics.reports.hidden', ['measures' => implode(__('web.analytics.list_separator'), array_map(self::label(...), $hidden))])]);
    }

    /** Every season, area and crop with all the figures, for people who want to work on them in Excel. */
    public function raw(Farm $farm, User $viewer): ReportTable
    {
        $table = $this->build($farm, $viewer, __('web.analytics.reports.raw'), 'season_area_crop', $this->offered($viewer, $farm));

        return new ReportTable($table->title, $table->columns, $table->rows);
    }

    /** @param Collection<int, SeasonFact> $facts */
    private static function measure(Collection $facts, string $measure): int|float|null
    {
        $first = fn (string $key) => $facts->filter(fn (SeasonFact $f) => $f->weather !== null)->avg(fn (SeasonFact $f) => $f->weather[$key]);
        $picked = $facts->filter(fn (SeasonFact $f) => $f->harvests > 0);
        $measured = $picked->filter(fn (SeasonFact $f) => $f->kgPerM3() !== null);
        $value = match ($measure) {
            'kg' => $facts->sum('kg'),
            'harvests' => $facts->sum('harvests'),
            'kg_tree' => YieldAnalysis::rate($picked, 'tree'),
            'kg_ha' => YieldAnalysis::rate($picked, 'ha'),
            // Trees of an area count once, however many seasons the row covers.
            'trees' => $facts->unique(fn (SeasonFact $f) => $f->plotId.$f->cropId)->sum('plants'),
            'fruit_tree' => $facts->whereNotNull('fruitPerTree')->avg('fruitPerTree'),
            'cost' => $facts->sum(fn (SeasonFact $f) => $f->cost()),
            'cost_kg' => $facts->sum('kg') > 0 ? $facts->sum(fn (SeasonFact $f) => $f->cost()) / $facts->sum('kg') : null,
            'revenue' => $facts->sum('revenue'),
            'profit' => $facts->sum('revenue') - $facts->sum(fn (SeasonFact $f) => $f->cost()),
            'water_m3' => $facts->sum('waterL') / 1000,
            'kg_m3' => $measured->isEmpty() ? null : $measured->sum('kg') / ($measured->sum('waterL') / 1000),
            'cases' => $facts->sum('cases'),
            'cases_100' => $facts->sum('plants') > 0 ? $facts->sum('casePlants') / $facts->sum('plants') * 100 : null,
            'ndvi' => $facts->whereNotNull('ndvi')->avg('ndvi'),
            // Areas that share a sample count it once.
            default => str_contains($measure, '.')
                ? $facts->filter(fn (SeasonFact $f) => isset($f->tests[$measure]))->unique(fn (SeasonFact $f) => $f->tests[$measure]['test'])->avg(fn (SeasonFact $f) => $f->tests[$measure]['value'])
                : $first($measure),
        };

        return $value === null ? null : round((float) $value, $measure === 'ndvi' || str_starts_with($measure, 'leaf.') ? 3 : 2);
    }
}

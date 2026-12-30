<?php

namespace App\Domains\Analytics\Services;

use App\Domains\Access\Enums\Permission;
use App\Domains\Analytics\Support\ReportTable;
use App\Domains\Analytics\Support\SeasonFact;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use App\Models\User;
use Illuminate\Support\Collection;

/** The organization's farms next to each other, for the farms this person can see that have the add-on. */
class FarmComparison
{
    public const MEASURES = ['kg_ha', 'kg_tree', 'cost_kg', 'profit', 'kg_m3', 'cases_100', 'ndvi'];

    public function __construct(
        private readonly SeasonFacts $facts,
        private readonly CropCatalogue $catalogue,
        private readonly AnalyticsAccess $access,
    ) {}

    /** @return array<string, mixed> */
    public function for(Farm $farm, User $user, ?string $cropId = null, ?string $year = null): array
    {
        $visible = Farm::query()->where('organization_id', $farm->organization_id)->where('is_active', true)->orderBy('name')->get()
            ->filter(fn (Farm $f) => in_array('compare', $this->access->tabs($user, $f), true));
        $farms = $visible->filter(fn (Farm $f) => $this->access->advanced($f));
        // Farms can have seasons of their own, so they are lined up by the year the season ends.
        $facts = $farms->mapWithKeys(fn (Farm $f) => [$f->id => $this->facts->for($f)->filter(fn (SeasonFact $s) => $s->harvests > 0)]);
        $all = $facts->flatten(1);
        $crops = $this->catalogue->byId($farm->organization_id);
        // Crops grown on the most farms first.
        $cropIds = $all->pluck('cropId')->unique()->sortByDesc(fn (string $id) => [$facts->filter(fn (Collection $c) => $c->contains('cropId', $id))->count(), $all->where('cropId', $id)->sum('kg')])->values();
        $cropId = $cropIds->contains($cropId) ? $cropId : $cropIds->first();
        $years = $all->where('cropId', $cropId)->map(fn (SeasonFact $f) => substr($f->to, 0, 4))->unique()->sortDesc()->values();
        $year = $years->contains($year) ? $year : $years->first();

        $rows = $farms->map(function (Farm $f) use ($facts, $cropId, $year, $user) {
            $rows = $facts[$f->id]->filter(fn (SeasonFact $s) => $s->cropId === $cropId && substr($s->to, 0, 4) === $year);
            $can = fn (Permission $p) => $this->access->can($user, $f, $p);
            $money = $can(Permission::CostsView) && $rows->isNotEmpty() ? CostAnalysis::totals($rows) : null;
            $water = $rows->filter(fn (SeasonFact $s) => $s->kgPerM3() !== null);
            $round = fn (?float $v, int $digits = 2) => $v === null ? null : round($v, $digits);

            return [
                'id' => $f->id, 'name' => $f->name, 'kg' => round((float) $rows->sum('kg'), 1),
                'kg_ha' => $round(YieldAnalysis::rate($rows, 'ha'), 1), 'kg_tree' => $round(YieldAnalysis::rate($rows, 'tree')),
                'cost_kg' => $money !== null && $money['cost'] > 0 ? $money['cost_per_kg'] : null, 'profit' => $money['profit'] ?? null,
                'kg_m3' => $can(Permission::IrrigationView) && $water->isNotEmpty() ? round($water->sum('kg') / ($water->sum('waterL') / 1000), 2) : null,
                'cases_100' => $can(Permission::HealthCasesView) && $rows->sum('plants') > 0 ? round($rows->sum('casePlants') / $rows->sum('plants') * 100, 1) : null,
                'ndvi' => $can(Permission::ImageryView) ? $round($rows->whereNotNull('ndvi')->avg('ndvi'), 3) : null,
            ];
        })->values();

        return [
            'crop_id' => $cropId, 'year' => $year, 'years' => $years->all(),
            'crops' => $cropIds->map(fn (string $id) => ['id' => $id, 'name' => $crops->get($id)['name'] ?? '—'])->all(),
            'farms' => $rows->all(),
            // Only figures at least one farm has.
            'measures' => array_values(array_filter(self::MEASURES, fn (string $m) => $rows->whereNotNull($m)->isNotEmpty())),
            'without_addon' => $visible->reject(fn (Farm $f) => $this->access->advanced($f))->pluck('name')->values()->all(),
            'currency' => __('billing.currencies.'.(tenant()?->currency ?? 'YER')),
        ];
    }

    /** @param array<string, mixed> $data */
    public function table(array $data): ReportTable
    {
        $rows = array_map(fn (array $f) => [$f['name'], $f['kg'], ...array_map(fn (string $m) => $f[$m], $data['measures'])], $data['farms']);
        $notes = [];
        $peer = $data['benchmark']['row'] ?? null;
        if ($peer !== null) {
            $rows[] = [$peer['name'], null, ...array_map(fn (string $m) => $peer[$m] ?? null, $data['measures'])];
            if (! empty($data['benchmark']['criteria'])) {
                $notes[] = __('web.analytics.benchmarks.criteria_line', ['criteria' => implode(__('web.analytics.list_separator'), $data['benchmark']['criteria'])]);
            }
        }

        return new ReportTable(
            collect([__('web.analytics.tabs.compare'), collect($data['crops'])->firstWhere('id', $data['crop_id'])['name'] ?? null, $data['year']])->filter()->implode(' · '),
            [
                ['label' => __('web.analytics.farm'), 'type' => 'text'], ['label' => __('web.analytics.harvested_kg'), 'type' => 'number'],
                ...array_map(fn (string $m) => ['label' => __("web.analytics.measures.{$m}"), 'type' => in_array($m, ['cost_kg', 'profit'], true) ? 'money' : 'number'], $data['measures']),
            ],
            $rows,
            $notes,
        );
    }
}

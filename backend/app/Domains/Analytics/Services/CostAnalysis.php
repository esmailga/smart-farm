<?php

namespace App\Domains\Analytics\Services;

use App\Domains\Analytics\Enums\CostCategory;
use App\Domains\Analytics\Support\ReportTable;
use App\Domains\Analytics\Support\SeasonFact;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use Illuminate\Support\Collection;

/** What each season cost, what a kg cost to grow and what was left after sales. */
class CostAnalysis
{
    public function __construct(
        private readonly SeasonFacts $facts,
        private readonly FarmCosts $costs,
        private readonly CropCatalogue $catalogue,
    ) {}

    /** @return array<string, mixed> */
    public function for(Farm $farm, ?string $periodId = null, ?string $cropId = null): array
    {
        $facts = $this->facts->for($farm);
        $periods = $facts->unique('periodId')->sortByDesc('from')->values();
        $period = $periods->firstWhere('periodId', $periodId) ?? $periods->first(fn (SeasonFact $f) => $f->from <= now()->toDateString()) ?? $periods->first();
        $crops = $this->catalogue->byId($farm->organization_id);
        $cropIds = $facts->pluck('cropId')->unique()->values();
        $cropId = $cropIds->contains($cropId) ? $cropId : null;
        $ofCrop = $facts->when($cropId, fn (Collection $c) => $c->where('cropId', $cropId));
        $rows = $ofCrop->where('periodId', $period?->periodId);

        return [
            'currency' => __('billing.currencies.'.$this->currency()),
            'period_id' => $period?->periodId,
            'crop_id' => $cropId,
            'periods' => $periods->map(fn (SeasonFact $f) => ['id' => $f->periodId, 'name' => $f->period])->all(),
            'crops' => $cropIds->map(fn (string $id) => ['id' => $id, 'name' => $crops->get($id)['name'] ?? '—'])->all(),
            'totals' => self::totals($rows),
            'categories' => self::categories($rows),
            'crop_rows' => $rows->groupBy('cropId')->map(fn (Collection $g, string $id) => ['name' => $crops->get($id)['name'] ?? '—', ...self::totals($g)])->sortByDesc('cost')->values()->all(),
            'rows' => $rows->map(fn (SeasonFact $f) => ['name' => $f->plot, 'crop' => $crops->get($f->cropId)['name'] ?? '—', ...self::totals(collect([$f]))])->sortByDesc('cost')->values()->all(),
            'trend' => $ofCrop->groupBy('periodId')->map(fn (Collection $g) => ['name' => $g->first()->period, 'from' => $g->first()->from, ...self::totals($g)])->sortBy('from')->values()->all(),
            'without_price' => $this->costs->withoutPrice($farm),
            // Costs of an area where nothing grows or was picked: nothing to divide them by.
            'unplaced' => $facts->isEmpty() ? round(array_sum(array_column($this->costs->entries($farm), 'amount')), 2)
                : round(max(0.0, array_sum(array_column($this->costs->entries($farm), 'amount')) - $facts->sum(fn (SeasonFact $f) => $f->cost())), 2),
            'uncounted' => array_values(array_map(fn (CostCategory $c) => $c->getLabel(), array_filter(
                [CostCategory::Labour, CostCategory::Water, CostCategory::Fuel],
                fn (CostCategory $c) => $rows->sum(fn (SeasonFact $f) => $f->costs[$c->value] ?? 0.0) == 0.0,
            ))),
        ];
    }

    /** @param array<string, mixed> $data */
    public function table(array $data): ReportTable
    {
        $money = fn (string $key) => ['label' => __('web.analytics.costs.'.$key), 'type' => 'money'];

        return new ReportTable(
            __('web.analytics.tabs.costs').' · '.(collect($data['periods'])->firstWhere('id', $data['period_id'])['name'] ?? '—'),
            [
                ['label' => __('web.analytics.area'), 'type' => 'text'], ['label' => __('web.analytics.crop'), 'type' => 'text'],
                ['label' => __('web.analytics.harvested_kg'), 'type' => 'number'],
                $money('cost'), $money('per_kg'), $money('revenue'), $money('profit'),
            ],
            array_map(fn (array $r) => [$r['name'], $r['crop'], $r['kg'], $r['cost'], $r['cost_per_kg'], $r['revenue'], $r['profit']], $data['rows']),
            [
                ...($data['without_price'] === [] ? [] : [__('web.analytics.costs.without_price', ['items' => implode(__('web.analytics.list_separator'), $data['without_price'])])]),
                ...($data['totals']['unpriced_kg'] > 0 ? [__('web.analytics.costs.unpriced_sales', ['kg' => number_format($data['totals']['unpriced_kg'])])] : []),
                __('web.analytics.costs.how'),
            ],
        );
    }

    public function currency(): string
    {
        return tenant()?->currency ?? 'YER';
    }

    /**
     * @param  Collection<int, SeasonFact>  $facts
     * @return array{kg: float, sold_kg: float, unpriced_kg: float, cost: float, revenue: float, profit: float, cost_per_kg: float|null, price_per_kg: float|null}
     */
    public static function totals(Collection $facts): array
    {
        $kg = (float) $facts->sum('kg');
        $cost = (float) $facts->sum(fn (SeasonFact $f) => $f->cost());
        $revenue = (float) $facts->sum('revenue');
        $priced = (float) $facts->sum('soldKg') - (float) $facts->sum('unpricedKg');

        return [
            'kg' => round($kg, 1), 'sold_kg' => round((float) $facts->sum('soldKg'), 1), 'unpriced_kg' => round((float) $facts->sum('unpricedKg'), 1),
            'cost' => round($cost, 2), 'revenue' => round($revenue, 2), 'profit' => round($revenue - $cost, 2),
            'cost_per_kg' => $kg > 0 ? round($cost / $kg, 2) : null,
            'price_per_kg' => $priced > 0 ? round($revenue / $priced, 2) : null,
        ];
    }

    /**
     * @param  Collection<int, SeasonFact>  $facts
     * @return list<array{id: string, name: string, amount: float}>
     */
    private static function categories(Collection $facts): array
    {
        $sums = [];
        foreach ($facts as $f) {
            foreach ($f->costs as $category => $amount) {
                $sums[$category] = ($sums[$category] ?? 0.0) + $amount;
            }
        }
        arsort($sums);

        return array_map(fn (string $c, float $amount) => ['id' => $c, 'name' => CostCategory::from($c)->getLabel(), 'amount' => round($amount, 2)], array_keys($sums), $sums);
    }
}

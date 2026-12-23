<?php

namespace App\Domains\Analytics\Services\Dashboard;

use App\Domains\Analytics\Enums\CostCategory;
use App\Domains\Analytics\Services\CostAnalysis;
use App\Domains\Analytics\Services\FarmCosts;
use App\Domains\Analytics\Services\SeasonFacts;
use App\Domains\Analytics\Services\YieldAnalysis;
use App\Domains\Analytics\Support\SeasonFact;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Harvest, money and yield of the season each farm is in now. Money and yield are read from
 * SeasonFacts, so they are the same numbers as on the farm's analytics pages.
 */
class SeasonFigures
{
    public function __construct(
        private readonly SeasonFacts $facts,
        private readonly YieldAnalysis $yield,
        private readonly FarmCosts $costs,
        private readonly CropCatalogue $catalogue,
    ) {}

    /**
     * Kg picked from the start of each farm's season to today, next to the same days a year earlier,
     * and kg by month for the last 12 months.
     *
     * @param  Collection<int, Farm>  $farms
     * @return array<string, mixed>
     */
    public function harvest(Organization $organization, Collection $farms): array
    {
        $now = $before = [];
        $periods = collect();
        foreach ($farms as $farm) {
            $today = CarbonImmutable::parse(self::today($farm));
            $period = $this->facts->periodFor($farm, $today->toDateString());
            $periods->push($period);
            $from = CarbonImmutable::parse($period['from']);
            foreach ($this->picked($farm, $from, $today) as $crop => $kg) {
                $now[$crop] = ($now[$crop] ?? 0.0) + $kg;
            }
            foreach ($this->picked($farm, $from->subYearNoOverflow(), $today->subYearNoOverflow()) as $crop => $kg) {
                $before[$crop] = ($before[$crop] ?? 0.0) + $kg;
            }
        }
        arsort($now);
        $names = $this->catalogue->byId($organization->id);

        return [
            // Farms can be in different seasons; then there is no one name or start to show.
            'season' => $periods->unique('id')->count() === 1 ? ['name' => $periods[0]['name'], 'from' => $periods[0]['from']] : null,
            'kg' => round(array_sum($now), 1), 'kg_before' => round(array_sum($before), 1),
            'crops' => array_map(fn (string $id) => [
                'id' => $id, 'name' => $names->get($id)['name'] ?? '—', 'kg' => round($now[$id] ?? 0.0, 1), 'kg_before' => round($before[$id] ?? 0.0, 1),
            ], array_keys($now + $before)),
            'months' => $this->months($organization, $farms),
        ];
    }

    /**
     * What the season cost and what its harvest was sold for, with what is missing from both.
     *
     * @param  Collection<int, Farm>  $farms
     * @return array<string, mixed>
     */
    public function money(Organization $organization, Collection $farms): array
    {
        $facts = collect();
        $unplaced = 0.0;
        $withoutPrice = [];
        foreach ($farms as $farm) {
            $period = $this->facts->periodFor($farm, self::today($farm))['id'];
            $facts = $facts->concat($this->facts->for($farm)->where('periodId', $period));
            $unplaced += $this->facts->unplacedCost($farm, $period);
            $withoutPrice = [...$withoutPrice, ...$this->costs->withoutPrice($farm)];
        }
        $totals = CostAnalysis::totals($facts);
        $categories = CostAnalysis::categories($facts);

        return [
            'cost' => $totals['cost'], 'sales' => $totals['revenue'], 'profit' => $totals['profit'],
            'cost_per_kg' => $totals['cost'] > 0 ? $totals['cost_per_kg'] : null, 'price_per_kg' => $totals['price_per_kg'],
            'categories' => $categories,
            'unpriced_kg' => $totals['unpriced_kg'],
            'without_price' => array_values(array_unique($withoutPrice)),
            'unplaced' => round($unplaced, 2),
            'uncounted' => array_values(array_map(fn (CostCategory $c) => $c->getLabel(), array_filter(
                [CostCategory::Labour, CostCategory::Water, CostCategory::Fuel],
                fn (CostCategory $c) => ! in_array($c->value, array_column($categories, 'id'), true),
            ))),
            'url' => $farms->count() === 1 ? route('farms.analytics', [$farms[0], 'costs']) : null,
        ];
    }

    /**
     * Each crop's yield this season and last, and what the season may bring in all.
     *
     * @param  Collection<int, Farm>  $farms
     * @return array{rows: list<array<string, mixed>>, url: string|null}
     */
    public function crops(Organization $organization, Collection $farms): array
    {
        $crops = [];
        foreach ($farms as $farm) {
            $current = $this->facts->periodFor($farm, self::today($farm));
            $facts = $this->facts->for($farm);
            $last = $facts->filter(fn (SeasonFact $f) => $f->to < $current['from'] && $f->harvests > 0);
            foreach ($facts->pluck('cropId')->unique() as $crop) {
                $own = $last->where('cropId', $crop);
                $season = $own->max('from');
                $crops[$crop]['now'][] = $facts->filter(fn (SeasonFact $f) => $f->cropId === $crop && $f->periodId === $current['id'] && $f->harvests > 0);
                $crops[$crop]['last'][] = $own->where('from', $season);
                // Without a harvest there is nothing to work a forecast out from.
                $forecast = $facts->contains(fn (SeasonFact $f) => $f->cropId === $crop && $f->harvests > 0) ? $this->yield->for($farm, $crop)['forecast'] : null;
                foreach ($forecast['rows'] ?? [] as $row) {
                    $crops[$crop]['forecast'] = ($crops[$crop]['forecast'] ?? 0.0) + $row['kg'];
                    $crops[$crop]['covered'] = ($crops[$crop]['covered'] ?? 0) + 1;
                }
                $crops[$crop]['areas'] = ($crops[$crop]['areas'] ?? 0) + $facts->where('cropId', $crop)
                    ->filter(fn (SeasonFact $f) => $f->plants > 0 || $f->periodId === $current['id'])->unique('plotId')->count();
            }
        }
        $names = $this->catalogue->byId($organization->id);
        $rows = [];
        foreach ($crops as $id => $crop) {
            $now = collect($crop['now'])->flatten(1);
            $last = collect($crop['last'])->flatten(1);
            if ($now->isEmpty() && $last->isEmpty()) {
                continue;
            }
            // One measure for both seasons, so that they can be compared.
            $per = YieldAnalysis::per($now->concat($last));
            $rate = fn (Collection $facts) => ($value = YieldAnalysis::rate($facts, $per)) === null ? null : round($value, 2);
            $rows[] = [
                'id' => $id, 'name' => $names->get($id)['name'] ?? '—', 'per' => $per,
                'kg' => round((float) $now->sum('kg'), 1), 'rate' => $rate($now),
                'last_kg' => round((float) $last->sum('kg'), 1), 'last_rate' => $rate($last),
                'forecast' => isset($crop['forecast']) ? round($crop['forecast'], 1) : null,
                'covered' => $crop['covered'] ?? 0, 'areas' => max($crop['areas'], $crop['covered'] ?? 0),
            ];
        }
        usort($rows, fn (array $a, array $b) => max($b['kg'], $b['last_kg']) <=> max($a['kg'], $a['last_kg']));

        return ['rows' => $rows, 'url' => $farms->count() === 1 ? route('farms.analytics', [$farms[0], 'yield']) : null];
    }

    /** @return array<string, float> crop => kg */
    private function picked(Farm $farm, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return self::harvests([$farm->id])->whereBetween('h.harvested_on', [$from->toDateString(), $to->toDateString()])
            ->groupBy('h.crop_id')->selectRaw('h.crop_id, SUM(l.quantity_base) AS kg')->pluck('kg', 'h.crop_id')
            ->map(fn ($kg) => (float) $kg)->all();
    }

    /**
     * @param  Collection<int, Farm>  $farms
     * @return list<array{month: string, label: string, kg: float}>
     */
    private function months(Organization $organization, Collection $farms): array
    {
        $today = CarbonImmutable::now($organization->timezone);
        $from = $today->startOfMonth()->subMonths(11);
        $kg = self::harvests($farms->modelKeys())->whereBetween('h.harvested_on', [$from->toDateString(), $today->toDateString()])
            ->groupByRaw("to_char(h.harvested_on, 'YYYY-MM')")->selectRaw("to_char(h.harvested_on, 'YYYY-MM') AS month, SUM(l.quantity_base) AS kg")->pluck('kg', 'month');

        return array_map(function (int $i) use ($from, $kg): array {
            $month = $from->addMonths($i);

            return ['month' => $month->format('Y-m'), 'label' => $month->translatedFormat('F Y'), 'kg' => round((float) ($kg[$month->format('Y-m')] ?? 0), 1)];
        }, range(0, 11));
    }

    /** @param list<string> $farmIds */
    private static function harvests(array $farmIds): Builder
    {
        return DB::table('harvests as h')->join('harvest_lots as l', 'l.harvest_id', '=', 'h.id')
            ->whereIn('h.farm_id', $farmIds)->whereNull('h.deleted_at')->whereNull('h.cancelled_at');
    }

    private static function today(Farm $farm): string
    {
        return now($farm->timezone)->toDateString();
    }
}

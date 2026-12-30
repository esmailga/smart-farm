<?php

namespace App\Domains\Analytics\Services;

use App\Domains\Access\Enums\Permission;
use App\Domains\Analytics\Support\ReportTable;
use App\Domains\Analytics\Support\SeasonFact;
use App\Domains\Farms\Models\Farm;
use App\Domains\Health\Enums\CaseOutcome;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Services\HealthReports;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Anonymous, aggregated "compared to farms in similar conditions" benchmarks for the
 * Advanced Analytics add-on. Never exposes individual peer farms or organizations,
 * enforces the platform admin's minimum-farms threshold, and respects module permissions.
 */
class PeerBenchmarks
{
    public function __construct(
        private readonly BenchmarkSettings $settings,
        private readonly SimilarFarms $similar,
        private readonly SeasonFacts $facts,
        private readonly AnalyticsAccess $access,
        private readonly HealthReports $health,
    ) {}

    /**
     * Yield tab benchmark: yield per ha / per tree compared to similar farms.
     *
     * @return array<string, mixed>|null
     */
    public function forYield(Farm $farm, ?string $cropId, ?int $year, string $per, ?float $yourMean): ?array
    {
        if (! $this->ready($farm) || $cropId === null) {
            return null;
        }

        return $this->inCentral(function () use ($farm, $cropId, $year, $per, $yourMean): array {
            $rootCrop = $this->similar->rootCropId($cropId);
            $peers = $this->similar->matching($farm, $cropId, $year);
            $perHa = [];
            $perTree = [];

            foreach ($peers as $peer) {
                $rows = $this->peerCropRows($peer, $rootCrop, $year);
                if ($rows->isEmpty()) {
                    continue;
                }
                if (($r = YieldAnalysis::rate($rows, 'ha')) !== null) {
                    $perHa[$peer->id] = $r;
                }
                if (($r = YieldAnalysis::rate($rows, 'tree')) !== null) {
                    $perTree[$peer->id] = $r;
                }
            }

            $yourRows = $this->peerCropRows($farm, $rootCrop, $year);
            $yourHa = $per === 'ha' ? $yourMean : YieldAnalysis::rate($yourRows, 'ha');
            $yourTree = $per === 'tree' ? $yourMean : YieldAnalysis::rate($yourRows, 'tree');

            $peerIds = array_unique([...array_keys($perHa), ...array_keys($perTree)]);

            return $this->payload(count($peerIds), array_values(array_filter([
                $this->metric('kg_ha', __('web.analytics.measures.kg_ha'), __('web.analytics.units.kg_ha'), 'number', $yourHa, $perHa, higherIsBetter: true, digits: 1),
                $this->metric('kg_tree', __('web.analytics.measures.kg_tree'), __('web.analytics.units.kg_tree'), 'number', $yourTree, $perTree, higherIsBetter: true, digits: 2),
            ])));
        });
    }

    /**
     * Costs tab benchmark: cost/kg, price/kg, profit/ha, and major cost shares (same currency only).
     *
     * @param  array<string, mixed>  $yourTotals
     * @param  list<array{id: string, name: string, amount: float}>  $yourCategories
     * @return array<string, mixed>|null
     */
    public function forCosts(Farm $farm, ?string $cropId, ?int $year, array $yourTotals, array $yourCategories, string $currency): ?array
    {
        if (! $this->ready($farm)) {
            return null;
        }

        return $this->inCentral(function () use ($farm, $cropId, $year, $yourTotals, $yourCategories, $currency): array {
            $rootCrop = $this->similar->rootCropId($cropId);
            $peers = $this->similar->matching($farm, $cropId, $year, sameCurrency: true);
            $costKg = $priceKg = $profitHa = $fertShare = $maintShare = [];

            foreach ($peers as $peer) {
                $rows = $this->peerCropRows($peer, $rootCrop, $year);
                if ($rows->isEmpty()) {
                    continue;
                }
                $totals = CostAnalysis::totals($rows);
                if ($totals['cost_per_kg'] !== null) {
                    $costKg[$peer->id] = (float) $totals['cost_per_kg'];
                }
                if ($totals['price_per_kg'] !== null) {
                    $priceKg[$peer->id] = (float) $totals['price_per_kg'];
                }
                $ha = $rows->sum(fn (SeasonFact $f) => $f->hectares() ?? 0.0);
                if ($ha > 0 && ($totals['cost'] > 0 || $totals['revenue'] > 0)) {
                    $profitHa[$peer->id] = $totals['profit'] / $ha;
                }
                if ($totals['cost'] > 0) {
                    $cats = collect(CostAnalysis::categories($rows))->keyBy('id');
                    $fertShare[$peer->id] = (($cats->get('fertilizer')['amount'] ?? 0.0) / $totals['cost']) * 100.0;
                    $maintShare[$peer->id] = (($cats->get('maintenance')['amount'] ?? 0.0) / $totals['cost']) * 100.0;
                }
            }

            $yourRows = $this->peerCropRows($farm, $rootCrop, $year);
            $yourHa = $yourRows->sum(fn (SeasonFact $f) => $f->hectares() ?? 0.0);
            $yourProfitHa = $yourHa > 0 ? round(((float) ($yourTotals['profit'] ?? 0)) / $yourHa, 0) : null;
            $yourCost = (float) ($yourTotals['cost'] ?? 0);
            $yourCats = collect($yourCategories)->keyBy('id');
            $yourFertShare = $yourCost > 0 ? (($yourCats->get('fertilizer')['amount'] ?? 0.0) / $yourCost) * 100.0 : null;
            $yourMaintShare = $yourCost > 0 ? (($yourCats->get('maintenance')['amount'] ?? 0.0) / $yourCost) * 100.0 : null;

            $peerIds = array_unique([...array_keys($costKg), ...array_keys($priceKg), ...array_keys($profitHa)]);

            return $this->payload(count($peerIds), array_values(array_filter([
                $this->metric('cost_per_kg', __('web.analytics.costs.per_kg'), $currency, 'money', $yourTotals['cost_per_kg'] ?? null, $costKg, higherIsBetter: false, digits: 2),
                $this->metric('price_per_kg', __('web.analytics.benchmarks.price_per_kg'), $currency, 'money', $yourTotals['price_per_kg'] ?? null, $priceKg, higherIsBetter: true, digits: 2),
                $this->metric('profit_per_ha', __('web.analytics.benchmarks.profit_per_ha'), $currency, 'money', $yourProfitHa, $profitHa, higherIsBetter: true, digits: 0),
                $this->metric('fertilizer_share', __('web.analytics.benchmarks.fertilizer_cost_share'), '%', 'percent', $yourFertShare, $fertShare, higherIsBetter: false, digits: 1),
                $this->metric('maintenance_share', __('web.analytics.benchmarks.maintenance_cost_share'), '%', 'percent', $yourMaintShare, $maintShare, higherIsBetter: false, digits: 1),
            ])));
        });
    }

    /**
     * Fertilizer tab benchmark: yield rate, fertilizer intensity (kg/ha), and fruit per tree.
     *
     * @return array<string, mixed>|null
     */
    public function forFertilizer(Farm $farm, ?string $cropId, ?int $year, string $per): ?array
    {
        if (! $this->ready($farm) || $cropId === null) {
            return null;
        }

        return $this->inCentral(function () use ($farm, $cropId, $year, $per): array {
            $rootCrop = $this->similar->rootCropId($cropId);
            $peers = $this->similar->matching($farm, $cropId, $year);
            $rates = $fertHa = $fruitTree = [];

            foreach ($peers as $peer) {
                $rows = $this->peerCropRows($peer, $rootCrop, $year);
                if ($rows->isEmpty()) {
                    continue;
                }
                if (($r = YieldAnalysis::rate($rows, $per)) !== null) {
                    $rates[$peer->id] = $r;
                }
                if (($intensity = $this->fertilizerPerHa($peer, $rows, $rootCrop)) !== null) {
                    $fertHa[$peer->id] = $intensity;
                }
                $fruit = $rows->whereNotNull('fruitPerTree');
                if ($fruit->isNotEmpty()) {
                    $fruitTree[$peer->id] = (float) $fruit->avg('fruitPerTree');
                }
            }

            $yourRows = $this->peerCropRows($farm, $rootCrop, $year);
            $yourRate = YieldAnalysis::rate($yourRows, $per);
            $yourFertHa = $this->fertilizerPerHa($farm, $yourRows, $rootCrop);
            $yourFruit = $yourRows->whereNotNull('fruitPerTree')->isNotEmpty() ? (float) $yourRows->whereNotNull('fruitPerTree')->avg('fruitPerTree') : null;
            $unit = __($per === 'tree' ? 'web.analytics.units.kg_tree' : 'web.analytics.units.kg_ha');
            $label = __($per === 'tree' ? 'web.analytics.measures.kg_tree' : 'web.analytics.measures.kg_ha');

            $peerIds = array_unique([...array_keys($rates), ...array_keys($fertHa), ...array_keys($fruitTree)]);

            return $this->payload(count($peerIds), array_values(array_filter([
                $this->metric('yield_rate', $label, $unit, 'number', $yourRate, $rates, higherIsBetter: true, digits: $per === 'tree' ? 2 : 1),
                $this->metric('fertilizer_kg_ha', __('web.analytics.benchmarks.fertilizer_per_ha'), __('web.analytics.units.kg_ha'), 'number', $yourFertHa, $fertHa, higherIsBetter: false, digits: 1),
                $this->metric('fruit_tree', __('web.analytics.measures.fruit_tree'), null, 'number', $yourFruit, $fruitTree, higherIsBetter: true, digits: 1),
            ])));
        });
    }

    /**
     * Conditions tab benchmark: yield, water efficiency, rainfall, GDD, and NDVI.
     *
     * @return array<string, mixed>|null
     */
    public function forConditions(Farm $farm, ?string $cropId, ?int $year, string $per, bool $weather, bool $water, bool $imagery): ?array
    {
        if (! $this->ready($farm) || $cropId === null) {
            return null;
        }

        return $this->inCentral(function () use ($farm, $cropId, $year, $per, $weather, $water, $imagery): array {
            $rootCrop = $this->similar->rootCropId($cropId);
            $peers = $this->similar->matching($farm, $cropId, $year);
            $rates = $kgM3 = $ndvi = $rain = $gdd = [];

            foreach ($peers as $peer) {
                $rows = $this->peerCropRows($peer, $rootCrop, $year);
                if ($rows->isEmpty()) {
                    continue;
                }
                if (($r = YieldAnalysis::rate($rows, $per)) !== null) {
                    $rates[$peer->id] = $r;
                }
                if ($water) {
                    $w = $rows->filter(fn (SeasonFact $f) => $f->kgPerM3() !== null);
                    if ($w->isNotEmpty() && $w->sum('waterL') > 0) {
                        $kgM3[$peer->id] = $w->sum('kg') / ($w->sum('waterL') / 1000.0);
                    }
                }
                if ($imagery && $rows->whereNotNull('ndvi')->isNotEmpty()) {
                    $ndvi[$peer->id] = (float) $rows->whereNotNull('ndvi')->avg('ndvi');
                }
                if ($weather) {
                    $wRows = $rows->filter(fn (SeasonFact $f) => $f->weather !== null);
                    if ($wRows->isNotEmpty()) {
                        $rain[$peer->id] = (float) $wRows->avg(fn (SeasonFact $f) => $f->weather['rain']);
                        $gdd[$peer->id] = (float) $wRows->avg(fn (SeasonFact $f) => $f->weather['gdd']);
                    }
                }
            }

            $yourRows = $this->peerCropRows($farm, $rootCrop, $year);
            $yourRate = YieldAnalysis::rate($yourRows, $per);
            $yourWaterRows = $yourRows->filter(fn (SeasonFact $f) => $f->kgPerM3() !== null);
            $yourKgM3 = $water && $yourWaterRows->isNotEmpty() && $yourWaterRows->sum('waterL') > 0
                ? $yourWaterRows->sum('kg') / ($yourWaterRows->sum('waterL') / 1000.0) : null;
            $yourNdvi = $imagery && $yourRows->whereNotNull('ndvi')->isNotEmpty() ? (float) $yourRows->whereNotNull('ndvi')->avg('ndvi') : null;
            $yourWeatherRows = $weather ? $yourRows->filter(fn (SeasonFact $f) => $f->weather !== null) : collect();
            $yourRain = $yourWeatherRows->isNotEmpty() ? (float) $yourWeatherRows->avg(fn (SeasonFact $f) => $f->weather['rain']) : null;
            $yourGdd = $yourWeatherRows->isNotEmpty() ? (float) $yourWeatherRows->avg(fn (SeasonFact $f) => $f->weather['gdd']) : null;

            $unit = __($per === 'tree' ? 'web.analytics.units.kg_tree' : 'web.analytics.units.kg_ha');
            $label = __($per === 'tree' ? 'web.analytics.measures.kg_tree' : 'web.analytics.measures.kg_ha');

            $peerIds = array_unique([...array_keys($rates), ...array_keys($kgM3), ...array_keys($ndvi), ...array_keys($rain)]);

            return $this->payload(count($peerIds), array_values(array_filter([
                $this->metric('yield_rate', $label, $unit, 'number', $yourRate, $rates, higherIsBetter: true, digits: $per === 'tree' ? 2 : 1),
                $water ? $this->metric('kg_m3', __('web.analytics.measures.kg_m3'), null, 'number', $yourKgM3, $kgM3, higherIsBetter: true, digits: 2) : null,
                $imagery ? $this->metric('ndvi', __('web.analytics.measures.ndvi'), null, 'number', $yourNdvi, $ndvi, higherIsBetter: true, digits: 3) : null,
                $weather ? $this->metric('rain', __('web.analytics.measures.rain'), null, 'number', $yourRain, $rain, higherIsBetter: true, digits: 1) : null,
                $weather ? $this->metric('gdd', __('web.analytics.measures.gdd'), null, 'number', $yourGdd, $gdd, higherIsBetter: true, digits: 0) : null,
            ])));
        });
    }

    /**
     * Soil & leaf tab benchmark: average soil/leaf measurements on similar farms.
     *
     * @param  list<array<string, mixed>>  $yourMeasurements
     * @return array<string, mixed>|null
     */
    public function forSoil(Farm $farm, ?string $cropId, array $yourMeasurements): ?array
    {
        if (! $this->ready($farm) || $cropId === null || $yourMeasurements === []) {
            return null;
        }

        return $this->inCentral(function () use ($farm, $cropId, $yourMeasurements): array {
            $rootCrop = $this->similar->rootCropId($cropId);
            $peers = $this->similar->matching($farm, $cropId);
            $byKey = [];
            $peerIds = [];

            foreach ($peers as $peer) {
                $rows = $this->peerCropRows($peer, $rootCrop, null);
                foreach ($yourMeasurements as $m) {
                    $k = $m['key'];
                    $vals = $rows->filter(fn (SeasonFact $f) => isset($f->tests[$k]))->map(fn (SeasonFact $f) => (float) $f->tests[$k]['value']);
                    if ($vals->isNotEmpty()) {
                        $byKey[$k][$peer->id] = (float) $vals->avg();
                        $peerIds[$peer->id] = true;
                    }
                }
            }

            $metrics = [];
            foreach ($yourMeasurements as $m) {
                $k = $m['key'];
                $pts = array_column($m['points'], 'x');
                $yours = $pts !== [] ? array_sum($pts) / count($pts) : null;
                $metric = $this->metric($k, $m['name'], null, 'number', $yours, $byKey[$k] ?? [], higherIsBetter: true, digits: 2);
                if ($metric !== null) {
                    $metrics[] = $metric;
                }
            }

            return $this->payload(count($peerIds), $metrics);
        });
    }

    /**
     * Disease tab benchmark: cases per 100 trees, recovery rate %, and average days to close.
     *
     * @param  list<string>  $conditionIds
     * @return array<string, mixed>|null
     */
    public function forDisease(Farm $farm, array $conditionIds, CarbonImmutable $from, CarbonImmutable $to): ?array
    {
        if (! $this->ready($farm)) {
            return null;
        }

        return $this->inCentral(function () use ($farm, $conditionIds, $from, $to): array {
            $rootConds = array_values(array_filter(array_map(fn (string $id) => $this->similar->rootConditionId($id), $conditionIds)));
            $peers = $this->similar->matching($farm, null, (int) $to->year);

            $peerCases100 = $peerRecovered = $peerDays = [];
            foreach ($peers as $peer) {
                $stats = $this->diseaseStats($peer, $rootConds, $from, $to);
                if ($stats['cases_100'] !== null) {
                    $peerCases100[$peer->id] = $stats['cases_100'];
                }
                if ($stats['recovery_pct'] !== null) {
                    $peerRecovered[$peer->id] = $stats['recovery_pct'];
                }
                if ($stats['days_to_close'] !== null) {
                    $peerDays[$peer->id] = $stats['days_to_close'];
                }
            }

            $yours = $this->diseaseStats($farm, $rootConds, $from, $to);
            $peerIds = array_unique([...array_keys($peerCases100), ...array_keys($peerRecovered), ...array_keys($peerDays)]);

            return $this->payload(count($peerIds), array_values(array_filter([
                $this->metric('cases_100', __('web.analytics.measures.cases_100'), null, 'number', $yours['cases_100'], $peerCases100, higherIsBetter: false, digits: 1),
                $this->metric('recovery_pct', __('web.analytics.benchmarks.recovery_rate'), '%', 'percent', $yours['recovery_pct'], $peerRecovered, higherIsBetter: true, digits: 1),
                $this->metric('days_to_close', __('web.analytics.disease.days'), null, 'number', $yours['days_to_close'], $peerDays, higherIsBetter: false, digits: 1),
            ])));
        });
    }

    /**
     * Farm comparison tab benchmark: returns an anonymous average row across all visible measures.
     *
     * @param  list<string>  $measures
     * @return array<string, mixed>|null
     */
    public function forCompare(Farm $farm, User $user, ?string $cropId, ?int $year, array $measures): ?array
    {
        if (! $this->ready($farm) || $cropId === null) {
            return null;
        }

        return $this->inCentral(function () use ($farm, $user, $cropId, $year, $measures): array {
            $rootCrop = $this->similar->rootCropId($cropId);
            $peers = $this->similar->matching($farm, $cropId, $year);
            $moneyPeers = $this->similar->matching($farm, $cropId, $year, sameCurrency: true)->pluck('id')->all();
            $buckets = array_fill_keys($measures, []);
            $peerIds = [];

            foreach ($peers as $peer) {
                $rows = $this->peerCropRows($peer, $rootCrop, $year);
                if ($rows->isEmpty()) {
                    continue;
                }
                $peerIds[$peer->id] = true;
                $this->fillCompareBuckets($peer, $rows, $measures, in_array($peer->id, $moneyPeers, true), $buckets);
            }

            $min = $this->settings->minFarms();
            $count = count($peerIds);
            $row = null;
            if ($count >= $min) {
                $row = ['id' => 'similar_farms', 'name' => __('web.analytics.benchmarks.peer_row', ['count' => $count]), 'kg' => null];
                foreach ($measures as $m) {
                    $vals = $buckets[$m] ?? [];
                    $digits = match ($m) {
                        'kg_ha', 'profit' => 1, 'ndvi' => 3, 'cases_100' => 1, default => 2,
                    };
                    $row[$m] = count($vals) >= $min ? round(array_sum($vals) / count($vals), $digits) : null;
                }
            }

            return [
                'status' => $count >= $min ? 'ready' : 'insufficient',
                'peer_farms' => $count,
                'min_farms' => $min,
                'criteria' => $this->settings->activeLabels(),
                'row' => $row,
                'can_see_money' => $this->access->can($user, $farm, Permission::CostsView),
            ];
        });
    }

    /**
     * Custom report builder benchmark: peer averages for every measure selected in the report.
     *
     * @param  list<string>  $measures
     * @param  array{crop_id?: string|null, period_id?: string|null}  $filters
     * @return array<string, mixed>|null
     */
    public function forReport(Farm $farm, User $user, array $measures, array $filters = []): ?array
    {
        if (! $this->ready($farm) || $measures === []) {
            return null;
        }

        return $this->inCentral(function () use ($farm, $user, $measures, $filters): array {
            $cropId = $filters['crop_id'] ?? null;
            $rootCrop = $this->similar->rootCropId($cropId);
            $year = null;
            if (! empty($filters['period_id'])) {
                $yourFacts = $this->facts->for($farm)->where('periodId', $filters['period_id']);
                $year = $yourFacts->isNotEmpty() ? (int) substr($yourFacts->first()->to, 0, 4) : null;
            }
            $peers = $this->similar->matching($farm, $cropId, $year);
            $moneyPeers = $this->similar->matching($farm, $cropId, $year, sameCurrency: true)->pluck('id')->all();

            $allowed = array_values(array_intersect($measures, app(ReportBuilder::class)->measuresFor($user, $farm)));
            $buckets = array_fill_keys($allowed, []);
            $yourValues = $this->reportMeasureValues($farm, $this->peerCropRows($farm, $rootCrop, $year), $allowed, true);
            $peerIds = [];

            foreach ($peers as $peer) {
                $rows = $this->peerCropRows($peer, $rootCrop, $year);
                if ($rows->isEmpty()) {
                    continue;
                }
                $peerIds[$peer->id] = true;
                $vals = $this->reportMeasureValues($peer, $rows, $allowed, in_array($peer->id, $moneyPeers, true));
                foreach ($vals as $m => $v) {
                    if ($v !== null) {
                        $buckets[$m][$peer->id] = $v;
                    }
                }
            }

            $currency = __('billing.currencies.'.(Organization::query()->find($farm->organization_id)?->currency ?? 'YER'));
            $metrics = [];
            foreach ($allowed as $m) {
                $isMoney = in_array($m, ['cost', 'cost_kg', 'revenue', 'profit'], true);
                $higher = ! in_array($m, ['cost', 'cost_kg', 'cases', 'cases_100', 'heat_days', 'frost_nights'], true);
                $metric = $this->metric(
                    $m,
                    ReportBuilder::label($m),
                    $isMoney ? $currency : null,
                    $isMoney ? 'money' : 'number',
                    $yourValues[$m] ?? null,
                    $buckets[$m] ?? [],
                    higherIsBetter: $higher,
                    digits: in_array($m, ['ndvi'], true) ? 3 : 2,
                );
                if ($metric !== null) {
                    $metrics[] = $metric;
                }
            }

            return $this->payload(count($peerIds), $metrics);
        });
    }

    /**
     * Dashboard benchmark summary for one farm (or the first advanced farm in a multi-farm view).
     * Includes yield, cost/kg, water efficiency, disease rate, NDVI, and task on-time rate.
     *
     * @return array<string, mixed>|null
     */
    public function forDashboard(Farm $farm, User $user): ?array
    {
        if (! $this->ready($farm)) {
            return null;
        }

        return $this->inCentral(function () use ($farm, $user): array {
            $year = (int) now($farm->timezone ?: config('app.timezone'))->year;
            $yourFacts = $this->facts->for($farm)->filter(fn (SeasonFact $f) => $f->harvests > 0);
            $topCrop = $yourFacts->groupBy('cropId')->sortByDesc(fn (Collection $g) => $g->sum('kg'))->keys()->first();
            $rootCrop = $this->similar->rootCropId($topCrop);

            $peers = $this->similar->matching($farm, $topCrop, $year);
            $moneyPeers = $this->similar->matching($farm, $topCrop, $year, sameCurrency: true)->pluck('id')->all();

            $canHarvest = $this->access->can($user, $farm, Permission::HarvestsView);
            $canCosts = $this->access->can($user, $farm, Permission::CostsView);
            $canWater = $this->access->can($user, $farm, Permission::IrrigationView);
            $canHealth = $this->access->can($user, $farm, Permission::HealthCasesView);
            $canImagery = $this->access->can($user, $farm, Permission::ImageryView);
            $canTasks = $this->access->can($user, $farm, Permission::TasksView);

            $yieldHa = $costKg = $waterEff = $cases100 = $ndvi = $taskOnTime = [];
            $peerIds = [];

            foreach ($peers as $peer) {
                $rows = $this->peerCropRows($peer, $rootCrop, $year);
                $hasAny = false;
                if ($canHarvest && ($r = YieldAnalysis::rate($rows, 'ha')) !== null) {
                    $yieldHa[$peer->id] = $r;
                    $hasAny = true;
                }
                if ($canCosts && in_array($peer->id, $moneyPeers, true) && $rows->isNotEmpty()) {
                    $t = CostAnalysis::totals($rows);
                    if ($t['cost_per_kg'] !== null) {
                        $costKg[$peer->id] = (float) $t['cost_per_kg'];
                        $hasAny = true;
                    }
                }
                if ($canWater) {
                    $w = $rows->filter(fn (SeasonFact $f) => $f->kgPerM3() !== null);
                    if ($w->isNotEmpty() && $w->sum('waterL') > 0) {
                        $waterEff[$peer->id] = $w->sum('kg') / ($w->sum('waterL') / 1000.0);
                        $hasAny = true;
                    }
                }
                if ($canHealth && $rows->sum('plants') > 0) {
                    $cases100[$peer->id] = $rows->sum('casePlants') / $rows->sum('plants') * 100.0;
                    $hasAny = true;
                }
                if ($canImagery && $rows->whereNotNull('ndvi')->isNotEmpty()) {
                    $ndvi[$peer->id] = (float) $rows->whereNotNull('ndvi')->avg('ndvi');
                    $hasAny = true;
                }
                if ($canTasks && ($rate = $this->taskOnTimeRate($peer)) !== null) {
                    $taskOnTime[$peer->id] = $rate;
                    $hasAny = true;
                }
                if ($hasAny) {
                    $peerIds[$peer->id] = true;
                }
            }

            $yourRows = $this->peerCropRows($farm, $rootCrop, $year);
            $yourYield = $canHarvest ? YieldAnalysis::rate($yourRows, 'ha') : null;
            $yourTotals = $canCosts && $yourRows->isNotEmpty() ? CostAnalysis::totals($yourRows) : null;
            $yourWaterRows = $canWater ? $yourRows->filter(fn (SeasonFact $f) => $f->kgPerM3() !== null) : collect();
            $yourWater = $yourWaterRows->isNotEmpty() && $yourWaterRows->sum('waterL') > 0
                ? $yourWaterRows->sum('kg') / ($yourWaterRows->sum('waterL') / 1000.0) : null;
            $yourCases = $canHealth && $yourRows->sum('plants') > 0 ? $yourRows->sum('casePlants') / $yourRows->sum('plants') * 100.0 : null;
            $yourNdvi = $canImagery && $yourRows->whereNotNull('ndvi')->isNotEmpty() ? (float) $yourRows->whereNotNull('ndvi')->avg('ndvi') : null;
            $yourTasks = $canTasks ? $this->taskOnTimeRate($farm) : null;
            $currency = __('billing.currencies.'.(Organization::query()->find($farm->organization_id)?->currency ?? 'YER'));

            return $this->payload(count($peerIds), array_values(array_filter([
                $canHarvest ? $this->metric('kg_ha', __('web.analytics.measures.kg_ha'), __('web.analytics.units.kg_ha'), 'number', $yourYield, $yieldHa, higherIsBetter: true, digits: 1) : null,
                $canCosts ? $this->metric('cost_per_kg', __('web.analytics.costs.per_kg'), $currency, 'money', $yourTotals['cost_per_kg'] ?? null, $costKg, higherIsBetter: false, digits: 2) : null,
                $canWater ? $this->metric('kg_m3', __('web.analytics.measures.kg_m3'), null, 'number', $yourWater, $waterEff, higherIsBetter: true, digits: 2) : null,
                $canHealth ? $this->metric('cases_100', __('web.analytics.measures.cases_100'), null, 'number', $yourCases, $cases100, higherIsBetter: false, digits: 1) : null,
                $canImagery ? $this->metric('ndvi', __('web.analytics.measures.ndvi'), null, 'number', $yourNdvi, $ndvi, higherIsBetter: true, digits: 3) : null,
                $canTasks ? $this->metric('task_on_time', __('web.analytics.benchmarks.tasks_on_time'), '%', 'percent', $yourTasks, $taskOnTime, higherIsBetter: true, digits: 1) : null,
            ])));
        });
    }

    /**
     * Yield report / Harvest summary report benchmark per crop.
     *
     * @param  list<string>  $cropIds
     * @return array<string, array{peer_farms: int, kg_per_ha: float|null, kg_per_plant: float|null}>
     */
    public function forYieldReport(Farm $farm, array $cropIds, ?int $year = null): array
    {
        if (! $this->ready($farm) || $cropIds === []) {
            return [];
        }

        return $this->inCentral(function () use ($farm, $cropIds, $year): array {
            $min = $this->settings->minFarms();
            $out = [];

            foreach (array_unique($cropIds) as $cropId) {
                $rootCrop = $this->similar->rootCropId($cropId);
                $peers = $this->similar->matching($farm, $cropId, $year);
                $perHa = $perTree = [];

                foreach ($peers as $peer) {
                    $rows = $this->peerCropRows($peer, $rootCrop, $year);
                    if ($rows->isEmpty()) {
                        continue;
                    }
                    if (($r = YieldAnalysis::rate($rows, 'ha')) !== null) {
                        $perHa[$peer->id] = $r;
                    }
                    if (($r = YieldAnalysis::rate($rows, 'tree')) !== null) {
                        $perTree[$peer->id] = $r;
                    }
                }

                $count = count(array_unique([...array_keys($perHa), ...array_keys($perTree)]));
                if ($count >= $min) {
                    $out[$cropId] = [
                        'peer_farms' => $count,
                        'kg_per_ha' => count($perHa) >= $min ? round(array_sum($perHa) / count($perHa), 1) : null,
                        'kg_per_plant' => count($perTree) >= $min ? round(array_sum($perTree) / count($perTree), 2) : null,
                    ];
                }
            }

            return $out;
        });
    }

    /**
     * Appends "Compared to farms in similar conditions" summary notes to an exported ReportTable
     * so PDF, Excel, and scheduled email reports include the peer benchmarks.
     *
     * @param  array<string, mixed>|null  $benchmark
     */
    public function appendToTable(ReportTable $table, ?array $benchmark): ReportTable
    {
        if ($benchmark === null || ($benchmark['status'] ?? null) !== 'ready' || empty($benchmark['metrics'])) {
            return $table;
        }

        $lines = [
            __('web.analytics.benchmarks.export_heading', ['count' => $benchmark['peer_farms']]),
        ];
        if (! empty($benchmark['criteria'])) {
            $lines[] = __('web.analytics.benchmarks.criteria_line', ['criteria' => implode(__('web.analytics.list_separator'), $benchmark['criteria'])]);
        }
        foreach ($benchmark['metrics'] as $m) {
            if ($m['peer_avg'] === null) {
                continue;
            }
            $unit = $m['unit'] ? ' '.$m['unit'] : '';
            $yours = $m['yours'] !== null ? $m['yours'].$unit : '—';
            $peer = $m['peer_avg'].$unit;
            $diff = $m['diff_pct'] !== null ? ' ('.($m['diff_pct'] > 0 ? '+' : '').$m['diff_pct'].'%)' : '';
            $lines[] = __('web.analytics.benchmarks.export_line', [
                'metric' => $m['label'],
                'yours' => $yours,
                'peers' => $peer,
                'diff' => $diff,
            ]);
        }

        return new ReportTable($table->title, $table->columns, $table->rows, [...$table->notes, ...$lines]);
    }

    private function ready(Farm $farm): bool
    {
        return $this->settings->enabled() && $this->access->advanced($farm);
    }

    /**
     * Runs a callback with tenancy paused so cross-organization queries bypass OrganizationScope,
     * then restores the caller's exact tenant context.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function inCentral(callable $callback): mixed
    {
        return tenancy()->initialized ? tenancy()->central($callback) : $callback();
    }

    /** @return Collection<int, SeasonFact> */
    private function peerCropRows(Farm $farm, ?string $rootCrop, ?int $year): Collection
    {
        return $this->facts->for($farm)
            ->filter(fn (SeasonFact $f) => $f->harvests > 0
                && ($rootCrop === null || $this->similar->rootCropId($f->cropId) === $rootCrop)
                && $this->similar->yearMatches($f->to, $year));
    }

    /**
     * @param  list<array<string, mixed>>  $metrics
     * @return array<string, mixed>
     */
    private function payload(int $peerFarms, array $metrics): array
    {
        $min = $this->settings->minFarms();
        $ready = $peerFarms >= $min && $metrics !== [];

        return [
            'status' => $ready ? 'ready' : 'insufficient',
            'peer_farms' => $peerFarms,
            'min_farms' => $min,
            'criteria' => $this->settings->activeLabels(),
            'metrics' => $ready ? $metrics : [],
        ];
    }

    /**
     * @param  array<string, float>  $peerValues
     * @return array<string, mixed>|null
     */
    private function metric(string $key, string $label, ?string $unit, string $type, ?float $yours, array $peerValues, bool $higherIsBetter, int $digits = 2): ?array
    {
        $min = $this->settings->minFarms();
        $count = count($peerValues);
        if ($count < $min) {
            return null;
        }
        $values = array_values($peerValues);
        sort($values);
        $avg = array_sum($values) / $count;
        $mid = intdiv($count, 2);
        $median = $count % 2 === 0 ? ($values[$mid - 1] + $values[$mid]) / 2.0 : $values[$mid];
        $diffPct = ($yours !== null && abs($avg) > 0.00001) ? round((($yours - $avg) / abs($avg)) * 100.0, 1) : null;

        return [
            'key' => $key,
            'label' => $label,
            'unit' => $unit,
            'type' => $type,
            'yours' => $yours !== null ? round($yours, $digits) : null,
            'peer_avg' => round($avg, $digits),
            'peer_median' => round($median, $digits),
            'diff_pct' => $diffPct,
            'higher_is_better' => $higherIsBetter,
            'peer_count' => $count,
        ];
    }

    /** @param Collection<int, SeasonFact> $rows */
    private function fertilizerPerHa(Farm $farm, Collection $rows, ?string $rootCrop): ?float
    {
        $ha = $rows->sum(fn (SeasonFact $f) => $f->hectares() ?? 0.0);
        if ($ha <= 0) {
            return null;
        }
        $given = $this->facts->fertilizers($farm)
            ->filter(fn (array $g) => $g['unit'] === 'kg' && ($rootCrop === null || $g['crop'] === null || $this->similar->rootCropId($g['crop']) === $rootCrop));
        if ($given->isEmpty()) {
            return null;
        }

        return (float) $given->sum('quantity') / $ha;
    }

    /**
     * @param  list<string>  $rootConditions
     * @return array{cases_100: float|null, recovery_pct: float|null, days_to_close: float|null}
     */
    private function diseaseStats(Farm $farm, array $rootConditions, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $cases = HealthCase::query()->withoutGlobalScopes()
            ->where('farm_id', $farm->id)->whereNull('deleted_at')
            ->whereBetween('opened_at', [$from->startOfDay(), $to->endOfDay()])
            ->with('diagnoses')->get();

        if ($rootConditions !== []) {
            $cases = $cases->filter(function (HealthCase $c) use ($rootConditions): bool {
                $main = $this->health->mainCondition($c);

                return $main !== null && in_array($this->similar->rootConditionId($main), $rootConditions, true);
            });
        }

        $plants = (int) DB::table('plants')->where('farm_id', $farm->id)->whereNull('deleted_at')->where('status', '!=', 'removed')->count();
        $affected = $cases->isEmpty() ? 0 : (int) DB::table('health_case_plants')->whereIn('health_case_id', $cases->pluck('id')->all())->distinct('plant_id')->count('plant_id');
        $cases100 = $plants > 0 && $cases->isNotEmpty() ? (($affected ?: $cases->count()) / $plants) * 100.0 : null;

        $closed = $cases->filter(fn (HealthCase $c) => $c->closed_at !== null);
        $recoveryPct = $closed->isNotEmpty()
            ? ($closed->filter(fn (HealthCase $c) => $c->outcome === CaseOutcome::Resolved)->count() / $closed->count()) * 100.0
            : null;
        $daysToClose = $closed->isNotEmpty()
            ? (float) $closed->avg(fn (HealthCase $c) => max(0, $c->opened_at->diffInDays($c->closed_at)))
            : null;

        return ['cases_100' => $cases100, 'recovery_pct' => $recoveryPct, 'days_to_close' => $daysToClose];
    }

    /**
     * @param  Collection<int, SeasonFact>  $rows
     * @param  list<string>  $measures
     * @param  array<string, array<string, float>>  $buckets
     */
    private function fillCompareBuckets(Farm $peer, Collection $rows, array $measures, bool $sameCurrency, array &$buckets): void
    {
        $money = $sameCurrency && $rows->isNotEmpty() ? CostAnalysis::totals($rows) : null;
        $water = $rows->filter(fn (SeasonFact $s) => $s->kgPerM3() !== null);

        foreach ($measures as $m) {
            $val = match ($m) {
                'kg_ha' => YieldAnalysis::rate($rows, 'ha'),
                'kg_tree' => YieldAnalysis::rate($rows, 'tree'),
                'cost_kg' => $money !== null && $money['cost'] > 0 ? (float) $money['cost_per_kg'] : null,
                'profit' => $money['profit'] ?? null,
                'kg_m3' => $water->isNotEmpty() && $water->sum('waterL') > 0 ? $water->sum('kg') / ($water->sum('waterL') / 1000.0) : null,
                'cases_100' => $rows->sum('plants') > 0 ? $rows->sum('casePlants') / $rows->sum('plants') * 100.0 : null,
                'ndvi' => $rows->whereNotNull('ndvi')->isNotEmpty() ? (float) $rows->whereNotNull('ndvi')->avg('ndvi') : null,
                default => null,
            };
            if ($val !== null) {
                $buckets[$m][$peer->id] = (float) $val;
            }
        }
    }

    /**
     * @param  Collection<int, SeasonFact>  $rows
     * @param  list<string>  $measures
     * @return array<string, float|null>
     */
    private function reportMeasureValues(Farm $farm, Collection $rows, array $measures, bool $sameCurrency): array
    {
        if ($rows->isEmpty()) {
            return [];
        }
        $money = $sameCurrency ? CostAnalysis::totals($rows) : null;
        $water = $rows->filter(fn (SeasonFact $s) => $s->kgPerM3() !== null);
        $wRows = $rows->filter(fn (SeasonFact $s) => $s->weather !== null);
        $out = [];

        foreach ($measures as $m) {
            if (str_contains($m, '.')) {
                $tested = $rows->filter(fn (SeasonFact $s) => isset($s->tests[$m]));
                $out[$m] = $tested->isNotEmpty() ? (float) $tested->avg(fn (SeasonFact $s) => $s->tests[$m]['value']) : null;

                continue;
            }
            $out[$m] = match ($m) {
                'kg' => (float) $rows->sum('kg'),
                'harvests' => (float) $rows->sum('harvests'),
                'kg_tree' => YieldAnalysis::rate($rows, 'tree'),
                'kg_ha' => YieldAnalysis::rate($rows, 'ha'),
                'trees' => (float) $rows->sum('plants'),
                'fruit_tree' => $rows->whereNotNull('fruitPerTree')->isNotEmpty() ? (float) $rows->whereNotNull('fruitPerTree')->avg('fruitPerTree') : null,
                'cost' => $money ? (float) $money['cost'] : null,
                'cost_kg' => $money && $money['cost'] > 0 ? (float) $money['cost_per_kg'] : null,
                'revenue' => $money ? (float) $money['revenue'] : null,
                'profit' => $money ? (float) $money['profit'] : null,
                'water_m3' => $rows->sum('waterL') > 0 ? $rows->sum('waterL') / 1000.0 : null,
                'kg_m3' => $water->isNotEmpty() && $water->sum('waterL') > 0 ? $water->sum('kg') / ($water->sum('waterL') / 1000.0) : null,
                'cases' => (float) $rows->sum('cases'),
                'cases_100' => $rows->sum('plants') > 0 ? $rows->sum('casePlants') / $rows->sum('plants') * 100.0 : null,
                'rain' => $wRows->isNotEmpty() ? (float) $wRows->avg(fn (SeasonFact $s) => $s->weather['rain']) : null,
                'gdd' => $wRows->isNotEmpty() ? (float) $wRows->avg(fn (SeasonFact $s) => $s->weather['gdd']) : null,
                'heat_days' => $wRows->isNotEmpty() ? (float) $wRows->avg(fn (SeasonFact $s) => $s->weather['heat_days']) : null,
                'frost_nights' => $wRows->isNotEmpty() ? (float) $wRows->avg(fn (SeasonFact $s) => $s->weather['frost_nights']) : null,
                'ndvi' => $rows->whereNotNull('ndvi')->isNotEmpty() ? (float) $rows->whereNotNull('ndvi')->avg('ndvi') : null,
                default => null,
            };
        }

        return $out;
    }

    /** Share of due tasks in the last 90 days completed on or before their due date. */
    private function taskOnTimeRate(Farm $farm): ?float
    {
        $since = now($farm->timezone ?: config('app.timezone'))->subDays(90)->toDateString();
        $today = now($farm->timezone ?: config('app.timezone'))->toDateString();
        $tasks = DB::table('tasks')
            ->where('farm_id', $farm->id)->whereNull('deleted_at')
            ->where('status', '!=', 'cancelled')
            ->whereNotNull('due_on')->whereBetween('due_on', [$since, $today])
            ->get(['due_on', 'status', 'completed_at']);
        if ($tasks->isEmpty()) {
            return null;
        }
        $onTime = $tasks->filter(fn (object $t) => $t->status === 'done' && $t->completed_at !== null && substr((string) $t->completed_at, 0, 10) <= substr((string) $t->due_on, 0, 10))->count();

        return ($onTime / $tasks->count()) * 100.0;
    }
}

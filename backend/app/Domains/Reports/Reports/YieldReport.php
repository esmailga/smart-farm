<?php

namespace App\Domains\Reports\Reports;

use App\Domains\Analytics\Services\PeerBenchmarks;
use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use App\Domains\Reports\Contracts\Report;
use App\Domains\Reports\Services\ReportContext;
use Illuminate\Support\Facades\DB;

/**
 * Yield by area, crop, variety and season for a period: what was harvested, what the
 * harvest plans expected, and the latest fruit estimate. Leaf crops (qat) show the
 * number of cuts. Yield per tree and per hectare is part of the Advanced Analytics
 * add-on.
 */
class YieldReport extends Report
{
    public static function key(): string
    {
        return 'harvest.yield';
    }

    public function requiredFeature(): FeatureCode
    {
        return FeatureCode::ReportsStandard;
    }

    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'season_id' => ['nullable', 'uuid'],
        ];
    }

    private const PLAN_DAY = 'COALESCE((SELECT MAX(hp.harvested_on) FROM harvests hp WHERE hp.harvest_plan_id = p.id AND hp.deleted_at IS NULL AND hp.cancelled_at IS NULL), p.planned_on)';

    public function run(ReportContext $context): array
    {
        return self::compute($context->farm, $context->parameters,
            app(Entitlements::class)->enabled($context->farm, FeatureCode::AnalyticsAdvanced));
    }

    /**
     * @param  array{from?: string|null, to?: string|null, season_id?: string|null}  $filters
     * @return array{per_area: bool, rows: list<array<string, mixed>>, crops: list<array<string, mixed>>}
     */
    public static function compute(Farm $farm, array $filters, bool $advanced): array
    {
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;
        $season = $filters['season_id'] ?? null;

        $actual = DB::table('harvest_lots as l')
            ->join('harvests as h', 'h.id', '=', 'l.harvest_id')
            ->where('h.farm_id', $farm->id)->whereNull('h.deleted_at')->whereNull('h.cancelled_at')
            ->when($from, fn ($q) => $q->where('h.harvested_on', '>=', $from))
            ->when($to, fn ($q) => $q->where('h.harvested_on', '<=', $to))
            ->when($season, fn ($q) => $q->where('h.season_id', $season))
            ->groupBy('h.land_unit_id', 'h.crop_id', 'h.crop_variety_id', 'h.season_id')
            ->select('h.land_unit_id', 'h.crop_id', 'h.crop_variety_id', 'h.season_id')
            ->selectRaw('SUM(l.quantity_base) AS kg, COUNT(DISTINCT h.id) AS harvests, MAX(h.cut_number) AS cuts, MAX(h.harvested_on) AS last_on')
            ->get();

        $planned = DB::table('harvest_plans as p')
            ->where('p.farm_id', $farm->id)->whereNull('p.deleted_at')->where('p.status', '!=', 'cancelled')
            // A plan picked early or late counts on the day it was picked.
            ->when($from, fn ($q) => $q->whereRaw(self::PLAN_DAY.' >= ?', [$from]))
            ->when($to, fn ($q) => $q->whereRaw(self::PLAN_DAY.' <= ?', [$to]))
            ->when($season, fn ($q) => $q->where('p.season_id', $season))
            ->groupBy('p.land_unit_id', 'p.crop_id', 'p.crop_variety_id', 'p.season_id')
            ->select('p.land_unit_id', 'p.crop_id', 'p.crop_variety_id', 'p.season_id')
            ->selectRaw('SUM(p.expected_kg) AS expected_kg, COUNT(*) AS plans')
            ->get();

        $units = DB::table('land_units')->where('farm_id', $farm->id)->get(['id', 'name', 'area_m2'])->keyBy('id');
        $seasons = DB::table('seasons')->where('organization_id', $farm->organization_id)->pluck('name', 'id');
        $catalogue = app(CropCatalogue::class)->byId($farm->organization_id);
        $plantsPerArea = DB::table('plants')->where('farm_id', $farm->id)->whereNull('deleted_at')->whereNotNull('land_unit_id')
            ->groupBy('land_unit_id', 'crop_id')->select('land_unit_id', 'crop_id')->selectRaw('COUNT(*) AS n')->get()
            ->keyBy(fn ($r) => $r->land_unit_id.'|'.$r->crop_id);

        $rows = [];
        $key = fn ($r) => implode('|', [$r->land_unit_id ?? '', $r->crop_id, $r->crop_variety_id ?? '', $r->season_id ?? '']);
        foreach ($actual as $r) {
            $rows[$key($r)] = ['src' => $r, 'kg' => (float) $r->kg, 'harvests' => (int) $r->harvests, 'cuts' => $r->cuts !== null ? (int) $r->cuts : null, 'expected_kg' => null, 'plans' => 0];
        }
        foreach ($planned as $r) {
            $rows[$key($r)] ??= ['src' => $r, 'kg' => 0.0, 'harvests' => 0, 'cuts' => null, 'expected_kg' => null, 'plans' => 0];
            $rows[$key($r)]['expected_kg'] = $r->expected_kg !== null ? (float) $r->expected_kg : null;
            $rows[$key($r)]['plans'] = (int) $r->plans;
        }

        $out = [];
        $crops = [];
        foreach ($rows as $row) {
            $r = $row['src'];
            $crop = $catalogue->get($r->crop_id);
            $unit = $r->land_unit_id ? $units->get($r->land_unit_id) : null;
            $variety = $r->crop_variety_id ? (collect($crop['varieties'] ?? [])->firstWhere('id', $r->crop_variety_id)['name'] ?? null) : null;
            $plants = $r->land_unit_id ? (int) ($plantsPerArea->get($r->land_unit_id.'|'.$r->crop_id)->n ?? 0) : 0;
            $entry = [
                'land_unit_id' => $r->land_unit_id,
                'land_unit' => $unit?->name,
                'crop_id' => $r->crop_id,
                'crop' => $crop ? ['code' => $crop['code'], 'name' => $crop['name'], 'image_url' => $crop['image_url'], 'leaf' => ($crop['harvest_part'] ?? null) === 'leaf'] : null,
                'variety' => $variety,
                'season' => $r->season_id ? ($seasons[$r->season_id] ?? null) : null,
                'kg' => round($row['kg'], 3),
                'harvests' => $row['harvests'],
                'cuts' => $row['cuts'],
                'expected_kg' => $row['expected_kg'] !== null ? round($row['expected_kg'], 3) : null,
                'difference_pct' => $row['expected_kg'] ? round(($row['kg'] - $row['expected_kg']) / $row['expected_kg'] * 100, 1) : null,
                'kg_per_plant' => $advanced && $plants > 0 ? round($row['kg'] / $plants, 3) : null,
                'kg_per_ha' => $advanced && $unit && (float) $unit->area_m2 > 0 ? round($row['kg'] / ((float) $unit->area_m2 / 10000), 1) : null,
            ];
            $out[] = $entry;

            $c = &$crops[$r->crop_id];
            $c ??= ['crop_id' => $r->crop_id, 'crop' => $entry['crop'], 'kg' => 0.0, 'expected_kg' => 0.0, 'has_expected' => false, 'harvests' => 0];
            $c['kg'] += $row['kg'];
            $c['harvests'] += $row['harvests'];
            if ($row['expected_kg'] !== null) {
                $c['expected_kg'] += $row['expected_kg'];
                $c['has_expected'] = true;
            }
            unset($c);
        }

        usort($out, fn ($a, $b) => [$a['crop']['name'] ?? '', $a['land_unit'] ?? '', $a['variety'] ?? ''] <=> [$b['crop']['name'] ?? '', $b['land_unit'] ?? '', $b['variety'] ?? '']);

        $year = $to !== null ? (int) substr($to, 0, 4) : ($from !== null ? (int) substr($from, 0, 4) : null);
        $peers = $advanced ? app(PeerBenchmarks::class)->forYieldReport($farm, array_keys($crops), $year) : [];
        foreach ($out as &$entry) {
            $peer = $peers[$entry['crop_id']] ?? null;
            $entry['peer_kg_per_plant'] = $peer['kg_per_plant'] ?? null;
            $entry['peer_kg_per_ha'] = $peer['kg_per_ha'] ?? null;
        }
        unset($entry);

        return [
            'per_area' => $advanced,
            'rows' => $out,
            'crops' => array_values(array_map(fn ($c) => [
                'crop_id' => $c['crop_id'], 'crop' => $c['crop'], 'kg' => round($c['kg'], 3), 'harvests' => $c['harvests'],
                'expected_kg' => $c['has_expected'] ? round($c['expected_kg'], 3) : null,
                'similar_farms' => $peers[$c['crop_id']] ?? null,
            ], $crops)),
        ];
    }
}

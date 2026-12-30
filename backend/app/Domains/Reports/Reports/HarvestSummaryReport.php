<?php

namespace App\Domains\Reports\Reports;

use App\Domains\Analytics\Services\PeerBenchmarks;
use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Reports\Contracts\Report;
use App\Domains\Reports\Services\ReportContext;
use Illuminate\Support\Facades\DB;

/**
 * Harvested quantity (kg) per crop and grade for a period. The breakdown by variety
 * is part of the Advanced Analytics add-on; standard reports stop at the crop.
 */
class HarvestSummaryReport extends Report
{
    public static function key(): string
    {
        return 'harvest.summary';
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
        ];
    }

    public function run(ReportContext $context): array
    {
        $advanced = app(Entitlements::class)->enabled($context->farm, FeatureCode::AnalyticsAdvanced);
        $result = self::summarize($context->farm->id, $context->farm->organization_id, $context->parameters, $advanced);
        if ($advanced) {
            $year = isset($context->parameters['to']) ? (int) substr((string) $context->parameters['to'], 0, 4) : null;
            $result['similar_farms'] = app(PeerBenchmarks::class)->forYieldReport(
                $context->farm,
                array_values(array_map(fn (array $c) => (string) $c['crop_id'], $result['crops'])),
                $year,
            );
        }

        return $result;
    }

    /**
     * @param  array{from?: string|null, to?: string|null}  $period
     * @return array{by_variety: bool, crops: list<array<string, mixed>>}
     */
    public static function summarize(string $farmId, string $organizationId, array $period, bool $byVariety): array
    {
        $rows = DB::table('harvest_lots as l')
            ->join('harvests as h', 'h.id', '=', 'l.harvest_id')
            ->leftJoin('harvest_grades as g', 'g.id', '=', 'l.harvest_grade_id')
            ->where('h.farm_id', $farmId)->whereNull('h.deleted_at')->whereNull('h.cancelled_at')
            ->when($period['from'] ?? null, fn ($q, $d) => $q->where('h.harvested_on', '>=', $d))
            ->when($period['to'] ?? null, fn ($q, $d) => $q->where('h.harvested_on', '<=', $d))
            ->groupBy('h.crop_id', 'l.harvest_grade_id', 'g.name', 'g.sort')
            ->when($byVariety, fn ($q) => $q->groupBy('h.crop_variety_id')->addSelect('h.crop_variety_id'))
            ->addSelect('h.crop_id', 'l.harvest_grade_id', 'g.name as grade', 'g.sort')
            ->selectRaw('SUM(l.quantity_base) AS kg, COUNT(DISTINCT h.id) AS harvests')
            ->orderBy('g.sort')
            ->get();

        $catalogue = app(CropCatalogue::class)->byId($organizationId);
        $crops = [];
        foreach ($rows as $row) {
            $crop = $catalogue->get($row->crop_id);
            $entry = &$crops[$row->crop_id];
            $entry ??= ['crop_id' => $row->crop_id, 'code' => $crop['code'] ?? null, 'name' => $crop['name'] ?? '', 'image_url' => $crop['image_url'] ?? null, 'kg' => 0.0, 'grades' => [], 'varieties' => []];
            $entry['kg'] += (float) $row->kg;
            $grade = $row->harvest_grade_id ?? 'none';
            $entry['grades'][$grade] ??= ['grade' => $row->grade, 'kg' => 0.0];
            $entry['grades'][$grade]['kg'] += (float) $row->kg;
            if ($byVariety) {
                $key = $row->crop_variety_id ?? 'none';
                $name = $row->crop_variety_id ? (collect($crop['varieties'] ?? [])->firstWhere('id', $row->crop_variety_id)['name'] ?? null) : null;
                $entry['varieties'][$key] ??= ['variety' => $name, 'kg' => 0.0];
                $entry['varieties'][$key]['kg'] += (float) $row->kg;
            }
            unset($entry);
        }

        return [
            'by_variety' => $byVariety,
            'crops' => array_values(array_map(fn (array $c) => [
                ...$c,
                'grades' => array_values($c['grades']),
                'varieties' => array_values($c['varieties']),
            ], $crops)),
        ];
    }
}

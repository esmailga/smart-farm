<?php

namespace App\Domains\Reports\Reports;

use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Farms\Models\Season;
use App\Domains\Reports\Contracts\Report;
use App\Domains\Reports\Services\ReportContext;

/**
 * Reference implementation of a standard report. Grows as domains are added
 * (plants, tasks, applications, harvests...).
 */
class FarmOverviewReport extends Report
{
    public static function key(): string
    {
        return 'farm.overview';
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
        $farm = $context->farm;

        return [
            'farm' => [
                'id' => $farm->id,
                'name' => $farm->name,
                'area_m2' => $farm->area_m2,
            ],
            'seasons' => Season::query()
                ->withoutGlobalScopes()
                ->where('organization_id', $farm->organization_id)
                ->where(fn ($q) => $q->where('farm_id', $farm->id)->orWhereNull('farm_id'))
                ->when($context->parameters['from'] ?? null, fn ($q, $from) => $q->whereDate('ends_on', '>=', $from))
                ->when($context->parameters['to'] ?? null, fn ($q, $to) => $q->whereDate('starts_on', '<=', $to))
                ->orderBy('starts_on')
                ->get(['id', 'name', 'starts_on', 'ends_on'])
                ->toArray(),
        ];
    }
}

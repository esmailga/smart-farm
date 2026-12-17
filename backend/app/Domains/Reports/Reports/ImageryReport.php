<?php

namespace App\Domains\Reports\Reports;

use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Imagery\Models\ImageryStat;
use App\Domains\Reports\Contracts\Report;
use App\Domains\Reports\Services\ReportContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Monthly average of a vegetation index per area, from the clear satellite scenes. */
class ImageryReport extends Report
{
    public static function key(): string
    {
        return 'imagery.vegetation';
    }

    public function requiredFeature(): FeatureCode
    {
        return FeatureCode::SatelliteImagery;
    }

    public function rules(): array
    {
        return [
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            'index' => ['nullable', 'in:'.implode(',', config('imagery.indices'))],
        ];
    }

    public function run(ReportContext $context): array
    {
        return self::compute($context->farm, $context->parameters['from'], $context->parameters['to'], $context->parameters['index'] ?? 'ndvi');
    }

    /** @return array{index: string, months: list<string>, areas: list<array<string, mixed>>} */
    public static function compute(Farm $farm, string $from, string $to, string $index = 'ndvi'): array
    {
        $stats = ImageryStat::query()->withoutGlobalScopes()->where('farm_id', $farm->id)->where('index', $index)
            ->whereBetween('acquired_on', [$from, $to])->orderBy('acquired_on')->get(['land_unit_id', 'acquired_on', 'mean']);

        $months = [];
        for ($m = CarbonImmutable::parse($from)->startOfMonth(); $m <= CarbonImmutable::parse($to); $m = $m->addMonth()) {
            $months[] = $m->format('Y-m');
        }
        $units = LandUnit::query()->withoutGlobalScopes()->whereIn('id', $stats->pluck('land_unit_id')->unique())
            ->orderBy('name')->get(['id', 'name', 'type']);

        $areas = $units->map(function (LandUnit $unit) use ($stats, $months) {
            /** @var Collection<int, ImageryStat> $own */
            $own = $stats->where('land_unit_id', $unit->id);
            $byMonth = $own->groupBy(fn (ImageryStat $s) => $s->acquired_on->format('Y-m'));

            return [
                'id' => $unit->id,
                'name' => $unit->name,
                'type_label' => $unit->type->getLabel(),
                'months' => collect($months)->mapWithKeys(fn (string $m) => [$m => $byMonth->has($m) ? round((float) $byMonth[$m]->avg('mean'), 3) : null])->all(),
                'scenes' => $own->count(),
                'average' => round((float) $own->avg('mean'), 3),
                'lowest' => round((float) $own->min('mean'), 3),
                'highest' => round((float) $own->max('mean'), 3),
            ];
        })->values()->all();

        return ['index' => $index, 'months' => $months, 'areas' => $areas];
    }
}

<?php

namespace App\Domains\Analysis\Services;

use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Enums\LabMethod;
use App\Domains\Analysis\Enums\Level;
use App\Domains\Analysis\Enums\Measurement;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Models\LabTestResult;
use App\Domains\Irrigation\Models\IrrigationPlan;
use App\Domains\Irrigation\Services\IrrigationSchedule;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the latest soil and water tests say about salt, for an irrigation plan. High and low
 * come only from the platform's ranges: without a range nothing is said.
 */
class SalinityAdvice
{
    public function __construct(private readonly MeasurementRanges $ranges, private readonly IrrigationSchedule $areas) {}

    /** @return list<string> */
    public function forPlan(IrrigationPlan $plan): array
    {
        $soil = $this->latest($plan, AnalysisKind::Soil, fn (Builder $q) => $q
            ->where(fn (Builder $q) => $q->whereNull('crop_id')->orWhere('crop_id', $plan->crop_id))
            ->when($plan->land_unit_id !== null, fn (Builder $q) => $q->where(fn (Builder $q) => $q->whereNull('land_unit_id')
                ->orWhereIn('land_unit_id', [...$this->areas->path([$plan->land_unit_id]), ...$this->areas->below([$plan->land_unit_id])]))));
        $advice = [];
        if ($soil !== null && $this->isHigh($soil, $plan->crop_id)) {
            $advice[] = $this->text('salinity_soil_high', $soil);
        }

        $sources = $plan->lines()->whereNotNull('irrigation_asset_id')->pluck('irrigation_asset_id')->unique();
        foreach ($sources as $source) {
            $water = $this->latest($plan, AnalysisKind::Water, fn (Builder $q) => $q->where('irrigation_asset_id', $source));
            if ($water === null) {
                continue;
            }
            $high = $this->isHigh($water, $plan->crop_id);
            if ($high) {
                $advice[] = $this->text('salinity_water_high', $water);
            }
            if ($high || $advice !== []) {
                $share = $this->leaching($plan, $water);
                if ($share !== null) {
                    $advice[] = __($share < 1 ? 'messages.salinity_leaching' : 'messages.salinity_leaching_impossible',
                        ['source' => "\u{2068}{$water->place()}\u{2069}", 'percent' => (int) ceil($share * 100)]);
                }
            }
        }

        return array_values(array_unique($advice));
    }

    /**
     * The share of the water that has to drain below the roots to keep the soil under the
     * platform's limit for the crop: ECw / (5 × ECe − ECw), from FAO Irrigation and Drainage
     * Paper 29. ECe is the saturated paste number, so only a range for that method is used.
     */
    private function leaching(IrrigationPlan $plan, LabTest $water): ?float
    {
        $limit = $this->ranges->find(AnalysisKind::Soil, Measurement::Salinity, $plan->crop_id, LabMethod::SaturatedPaste);
        if ($limit === null || $limit->method !== LabMethod::SaturatedPaste || (float) $limit->high_above <= 0) {
            return null;
        }
        $water = (float) $this->salinity($water)?->value;
        $room = 5 * (float) $limit->high_above - $water;

        return match (true) {
            $water <= 0 => null,
            $room <= 0 => 1.0,
            default => min(1.0, $water / $room),
        };
    }

    /** The newest sampled test with a salinity number. */
    private function latest(IrrigationPlan $plan, AnalysisKind $kind, \Closure $where): ?LabTest
    {
        return LabTest::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('farm_id', $plan->farm_id)->where('kind', $kind)
            ->whereNotNull('sampled_on')->whereHas('results', fn (Builder $q) => $q->where('measurement', Measurement::Salinity))->where($where)
            ->with(['results', 'landUnit', 'source'])->orderByDesc('sampled_on')->orderByDesc('created_at')->first();
    }

    private function salinity(LabTest $test): ?LabTestResult
    {
        return $test->results->firstWhere('measurement', Measurement::Salinity);
    }

    private function isHigh(LabTest $test, string $cropId): bool
    {
        $result = $this->salinity($test);

        return $result !== null && $this->ranges->find($test->kind, Measurement::Salinity, $cropId, $result->method)?->levelOf((float) $result->value) === Level::High;
    }

    private function text(string $key, LabTest $test): string
    {
        $value = rtrim(rtrim(number_format((float) $this->salinity($test)?->value, 2, '.', ''), '0'), '.');

        return __("messages.{$key}", ['place' => "\u{2068}{$test->place()}\u{2069}", 'value' => "\u{2068}{$value} dS/m\u{2069}",
            'date' => $test->sampled_on?->translatedFormat('j F Y') ?? '']);
    }
}

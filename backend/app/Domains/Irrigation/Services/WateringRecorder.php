<?php

namespace App\Domains\Irrigation\Services;

use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Irrigation\Enums\IrrigationMethod;
use App\Domains\Irrigation\Models\IrrigationAsset;
use App\Domains\Irrigation\Models\IrrigationPlanLine;
use App\Domains\Irrigation\Models\Watering;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Records a watering of an area, the whole farm, or some trees. */
class WateringRecorder
{
    /**
     * @param  array{land_unit_id?: string|null, plant_ids?: list<string>, irrigation_plan_line_id?: string|null,
     *     irrigation_asset_id?: string|null, method?: string|null, watered_on: string, hours?: mixed, litres?: mixed, notes?: string|null}  $data
     */
    public function record(Farm $farm, array $data): Watering
    {
        $line = null;
        if (! empty($data['irrigation_plan_line_id'])) {
            $line = IrrigationPlanLine::query()->with('plan')->find($data['irrigation_plan_line_id']);
            if (! $line || $line->plan?->farm_id !== $farm->id) {
                throw ValidationException::withMessages(['irrigation_plan_line_id' => __('messages.watering_plan_not_on_farm')]);
            }
        }
        if (! empty($data['land_unit_id']) && ! LandUnit::query()->withoutGlobalScopes()->where('farm_id', $farm->id)->whereKey($data['land_unit_id'])->exists()) {
            throw ValidationException::withMessages(['land_unit_id' => __('messages.fertilizer_area_not_on_farm')]);
        }
        $plantIds = array_values(array_unique($data['plant_ids'] ?? []));
        if ($plantIds !== [] && Plant::query()->withoutGlobalScopes()->where('farm_id', $farm->id)->whereIn('id', $plantIds)->count() !== count($plantIds)) {
            throw ValidationException::withMessages(['plant_ids' => __('messages.harvest_plants_not_found')]);
        }
        $source = $data['irrigation_asset_id'] ?? $line?->irrigation_asset_id;
        if ($source && ! IrrigationAsset::query()->withoutGlobalScopes()->where('farm_id', $farm->id)->whereKey($source)->exists()) {
            throw ValidationException::withMessages(['irrigation_asset_id' => __('messages.watering_source_not_on_farm')]);
        }
        $method = IrrigationMethod::tryFrom((string) ($data['method'] ?? '')) ?? $line?->method
            ?? throw ValidationException::withMessages(['method' => __('validation.required', ['attribute' => __('fields.irrigation_method')])]);

        return DB::transaction(function () use ($farm, $data, $line, $plantIds, $source, $method): Watering {
            $watering = Watering::query()->create([
                'organization_id' => $farm->organization_id,
                'farm_id' => $farm->id,
                'land_unit_id' => $data['land_unit_id'] ?? null,
                'irrigation_plan_id' => $line?->irrigation_plan_id,
                'irrigation_plan_line_id' => $line?->id,
                'irrigation_asset_id' => $source,
                'watered_on' => $data['watered_on'],
                'method' => $method,
                'hours' => filled($data['hours'] ?? null) ? $data['hours'] : null,
                'litres' => filled($data['litres'] ?? null) ? $data['litres'] : null,
                'plant_count' => count($plantIds),
                'notes' => $data['notes'] ?? null,
            ]);
            if ($plantIds !== []) {
                $watering->plants()->attach($plantIds);
            }

            return $watering;
        });
    }
}

<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Equipment\Models\Equipment;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Services\GeoJson;
use App\Domains\Irrigation\Enums\AssetCondition;
use App\Domains\Irrigation\Enums\IrrigationAssetType;
use App\Domains\Irrigation\Models\IrrigationAsset;
use App\Http\Controllers\Controller;
use App\Http\Presenters\MapPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Wells, pumps, tanks, valves and pipe lines drawn on the farm map. */
class IrrigationAssetController extends Controller
{
    public function __construct(private readonly GeoJson $geo, private readonly MapPresenter $presenter) {}

    public function store(Request $request, Farm $farm): JsonResponse
    {
        Gate::authorize('update', $farm);

        [$data, $units] = $this->validated($request, $farm);
        $asset = DB::transaction(function () use ($data, $units, $farm) {
            $asset = IrrigationAsset::query()->create([...$data, 'farm_id' => $farm->id]);
            $asset->landUnits()->sync($units ?? []);

            return $asset;
        });

        return response()->json(['asset' => $this->presenter->irrigationAsset($asset->fresh())], 201);
    }

    public function update(Request $request, Farm $farm, IrrigationAsset $irrigationAsset): JsonResponse
    {
        Gate::authorize('update', $irrigationAsset);

        [$data, $units] = $this->validated($request, $farm, $irrigationAsset);
        DB::transaction(function () use ($irrigationAsset, $data, $units) {
            $irrigationAsset->update($data);
            if ($units !== null) {
                $irrigationAsset->landUnits()->sync($irrigationAsset->type === IrrigationAssetType::Valve ? $units : []);
            }
        });

        return response()->json(['asset' => $this->presenter->irrigationAsset($irrigationAsset->fresh())]);
    }

    public function destroy(Farm $farm, IrrigationAsset $irrigationAsset): JsonResponse
    {
        Gate::authorize('delete', $irrigationAsset);
        $irrigationAsset->delete();

        return response()->json(['deleted' => true]);
    }

    /** @return array{0: array<string, mixed>, 1: list<string>|null} */
    private function validated(Request $request, Farm $farm, ?IrrigationAsset $asset = null): array
    {
        $sometimes = $asset ? ['sometimes'] : [];
        $data = $request->validate([
            'type' => [...$sometimes, 'required', Rule::enum(IrrigationAssetType::class)],
            'name' => [...$sometimes, 'required', 'string', 'max:255'],
            'code' => ['sometimes', 'nullable', 'string', 'max:32',
                Rule::unique('irrigation_assets', 'code')->where('farm_id', $farm->id)->whereNull('deleted_at')->ignore($asset?->id)],
            'geometry' => [...$sometimes, 'required', 'array'],
            'condition' => ['sometimes', Rule::enum(AssetCondition::class)],
            'depth_m' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:5000'],
            'capacity_m3' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:10000000'],
            'flow_rate_m3h' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000'],
            'diameter_mm' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:5000'],
            'equipment_id' => ['sometimes', 'nullable', 'uuid'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'land_unit_ids' => ['sometimes', 'array', 'max:500'],
            'land_unit_ids.*' => ['uuid', Rule::exists('land_units', 'id')->where('farm_id', $farm->id)->whereNull('deleted_at')],
        ]);

        $type = isset($data['type']) ? IrrigationAssetType::from($data['type']) : $asset?->type;
        if ($asset && $type !== $asset->type && ! isset($data['geometry'])) {
            // A changed type keeps the drawing only if the shape still fits.
            $data['geometry'] = $this->presenter->geometry($asset->geometry);
        }
        if (isset($data['geometry'])) {
            $data['geometry'] = $this->geo->toGeometry($data['geometry'], [$type->shape()]);
        }

        if (! empty($data['equipment_id'])) {
            $exists = Equipment::query()->forFarm($farm->id)->whereKey($data['equipment_id'])->exists();
            if (! $exists) {
                throw ValidationException::withMessages(['equipment_id' => __('messages.irrigation_equipment_unknown')]);
            }
        }

        // Details that don't apply to the type are cleared.
        foreach (['depth_m', 'capacity_m3', 'flow_rate_m3h', 'diameter_mm', 'equipment_id'] as $field) {
            if (! in_array($field, $type->fields(), true) && ($asset === null || isset($data['type']))) {
                $data[$field] = null;
            }
        }

        $units = $data['land_unit_ids'] ?? null;
        unset($data['land_unit_ids']);
        if ($type !== IrrigationAssetType::Valve) {
            $units = $asset === null || isset($data['type']) ? [] : null;
        }

        return [$data, $units];
    }
}

<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Enums\LandUnitType;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Services\GeoFileReader;
use App\Domains\Farms\Services\GeoJson;
use App\Domains\Tasks\Services\AreaTasks;
use App\Http\Controllers\Controller;
use App\Http\Presenters\MapPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\ValidationException;

class LandUnitController extends Controller
{
    private const GEOMETRY_TYPES = [...GeoJson::AREA_TYPES, ...GeoJson::LINE_TYPES];

    public function __construct(private readonly GeoJson $geo, private readonly MapPresenter $presenter, private readonly CropCatalogue $catalogue) {}

    public function store(Request $request, Farm $farm): JsonResponse
    {
        Gate::authorize('update', $farm);

        $data = $this->validated($request, $farm);
        $unit = LandUnit::query()->create([...$data, 'farm_id' => $farm->id]);

        return response()->json(['land_unit' => $this->presenter->landUnit($unit->fresh())], 201);
    }

    public function update(Request $request, Farm $farm, LandUnit $landUnit): JsonResponse
    {
        Gate::authorize('update', $landUnit);

        $landUnit->update($this->validated($request, $farm, $landUnit));

        return response()->json(['land_unit' => $this->presenter->landUnit($landUnit->fresh())]);
    }

    /** What deleting the area takes with it, to say so before it happens. */
    public function deletion(Farm $farm, LandUnit $landUnit, AreaTasks $tasks): JsonResponse
    {
        Gate::authorize('delete', $landUnit);

        return response()->json(['open_tasks' => $tasks->count($landUnit)]);
    }

    public function destroy(Request $request, Farm $farm, LandUnit $landUnit): JsonResponse
    {
        Gate::authorize('delete', $landUnit);

        DB::transaction(fn () => $landUnit->delete());

        return response()->json(['deleted' => true, 'tasks' => TaskController::forMap($farm, $request->user())]);
    }

    /** Areas and lines from a GeoJSON / KML / KMZ file. Preview first, then commit. */
    public function import(Request $request, Farm $farm, GeoFileReader $reader): JsonResponse
    {
        Gate::authorize('update', $farm);

        $data = $request->validate([
            'file' => ['required', 'file', 'max:10240'],
            'type' => ['required', Rule::enum(LandUnitType::class)],
            'parent_id' => ['nullable', 'uuid', $this->unitOfFarm($farm)],
            'commit' => ['sometimes', 'boolean'],
        ]);

        $features = array_values(array_filter(
            $reader->read($data['file']),
            fn (array $f) => in_array($f['geometry']['type'] ?? null, self::GEOMETRY_TYPES, true),
        ));
        if ($features === []) {
            throw ValidationException::withMessages(['file' => __('messages.import_no_areas')]);
        }

        $type = LandUnitType::from($data['type']);
        $items = [];
        foreach ($features as $i => $feature) {
            $props = array_change_key_case($feature['properties'], CASE_LOWER);
            $name = trim((string) ($props['name'] ?? $props['الاسم'] ?? ''));
            $items[] = [
                'geometry' => $this->geo->toGeometry($feature['geometry'], self::GEOMETRY_TYPES, 'file'),
                'name' => mb_substr($name !== '' ? $name : __('messages.imported_unit_name', ['type' => $type->getLabel(), 'number' => $i + 1]), 0, 255),
            ];
        }

        if (! $request->boolean('commit')) {
            return response()->json([
                'count' => count($items),
                'names' => array_slice(array_column($items, 'name'), 0, 50),
            ]);
        }

        DB::transaction(function () use ($items, $farm, $type, $data): void {
            foreach ($items as $item) {
                LandUnit::query()->create([
                    'farm_id' => $farm->id,
                    'parent_id' => $data['parent_id'] ?? null,
                    'type' => $type,
                    'name' => $item['name'],
                    'geometry' => $item['geometry'],
                ]);
            }
        });

        return response()->json(['created' => count($items)], 201);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, Farm $farm, ?LandUnit $unit = null): array
    {
        $partial = $unit !== null;
        $sometimes = $partial ? ['sometimes'] : [];

        $data = $request->validate([
            'type' => [...$sometimes, 'required', Rule::enum(LandUnitType::class)],
            'name' => [...$sometimes, 'required', 'string', 'max:255'],
            'code' => ['sometimes', 'nullable', 'string', 'max:32',
                Rule::unique('land_units', 'code')->where('farm_id', $farm->id)->whereNull('deleted_at')->ignore($unit?->id),
            ],
            'parent_id' => ['sometimes', 'nullable', 'uuid', $this->unitOfFarm($farm)],
            'geometry' => ['sometimes', 'nullable', 'array'],
            'color' => ['sometimes', 'nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'sort' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'crop_id' => ['sometimes', 'nullable', 'uuid'],
            'crop_variety_id' => ['sometimes', 'nullable', 'uuid'],
            'planted_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:'.$farm->today()->toDateString()],
        ]);

        if (array_key_exists('crop_id', $data)) {
            $changed = $data['crop_id'] !== $unit?->crop_id;
            $crop = $this->catalogue->resolveSelection($farm->organization_id, $data['crop_id'], $data['crop_variety_id'] ?? null, null, allowHidden: ! $changed);
            if ($changed) {
                $this->catalogue->assertCropAllowed($farm, $crop['crop_id'], exceptUnitId: $unit?->id);
            }
            $data = [...$data, 'crop_id' => $crop['crop_id'], 'crop_variety_id' => $crop['crop_variety_id']];
            if ($crop['crop_id'] === null) {
                $data['planted_on'] = null;
            }
        } else {
            unset($data['crop_variety_id']);
        }

        if (array_key_exists('geometry', $data)) {
            $data['geometry'] = $data['geometry'] === null ? null : $this->geo->toGeometry($data['geometry'], self::GEOMETRY_TYPES);
        }

        return $data;
    }

    private function unitOfFarm(Farm $farm): Exists
    {
        return Rule::exists('land_units', 'id')->where('farm_id', $farm->id)->whereNull('deleted_at');
    }
}

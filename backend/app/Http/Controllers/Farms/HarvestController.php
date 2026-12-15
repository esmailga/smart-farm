<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use App\Domains\Inventory\Models\Harvest;
use App\Domains\Inventory\Models\HarvestGrade;
use App\Domains\Inventory\Models\HarvestLot;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\HarvestRecorder;
use App\Domains\Reports\Reports\HarvestSummaryReport;
use App\Filament\Concerns\InventorySchema;
use App\Http\Controllers\Controller;
use App\Http\Presenters\MapPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Harvest logging from the farm map, and the farm's harvest list. */
class HarvestController extends Controller
{
    public function index(Request $request, Farm $farm, CropCatalogue $catalogue, Entitlements $entitlements, MapPresenter $presenter): Response
    {
        Gate::authorize('view', $farm);

        $period = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $period['from'] ??= now()->startOfYear()->toDateString();
        $period['to'] ??= now()->toDateString();

        $crops = $catalogue->byId($farm->organization_id);
        $harvests = Harvest::query()->where('farm_id', $farm->id)
            ->whereBetween('harvested_on', [$period['from'], $period['to']])
            ->with(['lots.grade', 'lots.warehouse', 'landUnit'])
            ->orderByDesc('harvested_on')->orderByDesc('created_at')
            ->limit(200)->get();

        return Inertia::render('Harvests/Index', [
            'farm' => ['id' => $farm->id, 'name' => $farm->name, 'map_url' => route('farms.map', $farm)],
            'period' => $period,
            'summary' => HarvestSummaryReport::summarize($farm->id, $farm->organization_id, $period,
                $entitlements->enabled($farm, FeatureCode::AnalyticsAdvanced)),
            'harvests' => $harvests->map(function (Harvest $harvest) use ($crops) {
                $crop = $crops->get($harvest->crop_id);

                return [
                    'id' => $harvest->id,
                    'harvested_on' => $harvest->harvested_on->toDateString(),
                    'crop' => $crop ? ['code' => $crop['code'], 'name' => $crop['name'], 'image_url' => $crop['image_url']] : null,
                    'variety' => $harvest->crop_variety_id ? (collect($crop['varieties'] ?? [])->firstWhere('id', $harvest->crop_variety_id)['name'] ?? null) : null,
                    'land_unit' => $harvest->landUnit?->name,
                    'plant_count' => $harvest->plant_count,
                    'notes' => $harvest->notes,
                    'lots' => $harvest->lots->map(fn (HarvestLot $lot) => [
                        'code' => $lot->code,
                        'grade' => $lot->grade?->name,
                        'quantity' => (float) $lot->quantity,
                        'unit' => InventorySchema::symbol($lot->unit),
                        'kg' => (float) $lot->quantity_base,
                        'warehouse' => $lot->warehouse->name,
                    ]),
                ];
            }),
        ]);
    }

    public function store(Request $request, Farm $farm, HarvestRecorder $recorder): JsonResponse
    {
        Gate::authorize('record', [Harvest::class, $farm]);

        $data = $request->validate([
            'harvested_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'crop_id' => ['nullable', 'uuid'],
            'crop_variety_id' => ['nullable', 'uuid'],
            'land_unit_id' => ['nullable', 'uuid'],
            'plant_ids' => ['nullable', 'array', 'max:20000'],
            'plant_ids.*' => ['uuid'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'phi_override_reason' => ['nullable', 'string', 'max:2000'],
            'lots' => ['required', 'array', 'min:1', 'max:20'],
            'lots.*.harvest_grade_id' => ['nullable', 'uuid'],
            'lots.*.quantity' => ['required', 'numeric', 'gt:0', 'max:100000000'],
            'lots.*.unit' => ['required', 'string', 'max:32'],
            'lots.*.warehouse_id' => ['required', 'uuid'],
        ]);

        $harvest = $recorder->record($farm, $data);

        return response()->json([
            'harvest' => ['id' => $harvest->id, 'lots' => $harvest->lots->pluck('code')],
        ], 201);
    }

    /**
     * What the harvest dialog offers on this farm.
     *
     * @return array<string, mixed>
     */
    public static function options(Farm $farm): array
    {
        return [
            'grades' => HarvestGrade::query()->where('is_active', true)->orderBy('sort')->get(['id', 'name'])
                ->map(fn ($g) => ['value' => $g->id, 'label' => $g->name])->all(),
            'warehouses' => Warehouse::query()->forFarm($farm->id)->where('is_active', true)->orderBy('farm_id')->orderBy('name')->get()
                ->map(fn (Warehouse $w) => ['value' => $w->id, 'label' => $w->name, 'shared' => $w->farm_id === null])->all(),
            'can_override_phi' => Gate::allows('overridePhi', [Harvest::class, $farm]),
            'units' => collect(InventorySchema::units('mass'))->map(fn ($label, $code) => ['value' => $code, 'label' => $label])->values()->all(),
        ];
    }
}

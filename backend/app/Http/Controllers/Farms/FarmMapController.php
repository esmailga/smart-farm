<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Calendar\Models\StageObservation;
use App\Domains\Equipment\Models\Equipment;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\PlantStem;
use App\Domains\Farms\Services\GridGenerator;
use App\Domains\Farms\Services\LandUnitHierarchy;
use App\Domains\Farms\Services\PlantImporter;
use App\Domains\Farms\Services\PlantPlacement;
use App\Domains\Fertilization\Models\FertilizerApplication;
use App\Domains\Harvest\Models\Fruit;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Inventory\Models\Harvest;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Irrigation\Models\Watering;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Services\TaskBoard;
use App\Domains\Tenancy\Models\Organization;
use App\Http\Controllers\Controller;
use App\Http\Presenters\MapPresenter;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class FarmMapController extends Controller
{
    public function show(Request $request, Farm $farm, MapPresenter $presenter, LandUnitHierarchy $hierarchy, PlantPlacement $placement): Response
    {
        $units = LandUnit::query()->where('farm_id', $farm->id)->orderBy('sort')->orderBy('name')->get();
        /** @var Organization $organization */
        $organization = tenant();

        $bounds = $presenter->bounds($farm);

        return Inertia::render('Farms/Map', [
            'farm' => [
                'id' => $farm->id,
                'name' => $farm->name,
                'code' => $farm->code,
                'organization' => $organization->name,
                'area_m2' => $farm->area_m2 !== null ? (float) $farm->area_m2 : null,
                'location' => $presenter->farmLocation($farm),
                'map_locked' => (bool) $farm->map_locked,
                'map_zoom' => $farm->map_zoom,
            ],
            'landUnits' => $presenter->landUnits($farm, $units),
            'tree' => $hierarchy->tree($units),
            'irrigationAssets' => $presenter->irrigationAssets($farm),
            'bounds' => $bounds,
            'options' => [
                ...$presenter->options($farm->organization_id),
                'grid_patterns' => array_map(fn (string $p) => ['value' => $p, 'label' => __('web.grid.patterns.'.$p)], GridGenerator::PATTERNS),
                'import_extensions' => PlantImporter::EXTENSIONS,
                'max_batch' => PlantPlacement::MAX_BATCH,
                'harvest' => HarvestController::options($farm),
                'fertilizer' => FertilizerApplicationController::options($farm),
                'irrigation' => WateringController::options($farm),
                'task_workers' => Gate::allows('manageFarm', [Task::class, $farm])
                    ? app(TaskBoard::class)->workers($farm)->map(fn ($u) => ['value' => $u->id, 'label' => $u->name])->all() : [],
                'pumps' => Equipment::query()->forFarm($farm->id)->orderBy('name')->get(['id', 'name'])
                    ->map(fn (Equipment $e) => ['id' => $e->id, 'name' => $e->name])->values()->all(),
            ],
            'map' => [
                'basemap' => config('map.basemap'),
                'default_center' => config('map.default_center'),
                'default_zoom' => config('map.default_zoom'),
                'initial_view' => $presenter->initialView($farm, $bounds),
                'lock_bounds' => $farm->map_locked ? $presenter->lockBounds($farm) : null,
                'lock_min_zoom' => $farm->map_locked ? $presenter->lockMinZoom($farm) : null,
            ],
            'plantUsage' => $placement->usage($farm),
            'tasks' => TaskController::forMap($farm, $request->user()),
            'visit_request' => OnSiteVisitController::propsFor($request->user(), $farm),
            'can' => [
                'edit' => Gate::allows('update', $farm),
                'lock_map' => Gate::allows('lockMap', $farm),
                'harvest' => Gate::allows('record', [Harvest::class, $farm]),
                'report' => Gate::allows('report', [HealthCase::class, $farm]),
                'cases' => Gate::allows('report', [HealthCase::class, $farm]) || Gate::allows('viewAll', [HealthCase::class, $farm]),
                'stages' => Gate::allows('record', [StageObservation::class, $farm]),
                'fertilizer' => Gate::allows('record', [FertilizerApplication::class, $farm]),
                'irrigation' => Gate::allows('record', [Watering::class, $farm]),
                'tasks_manage' => Gate::allows('manageFarm', [Task::class, $farm]),
                'tasks_own' => Gate::allows('createOwn', [Task::class, $farm]),
                'fruit' => Gate::allows('recordFruit', [Fruit::class, $farm]),
                'stems' => Gate::allows('record', [PlantStem::class, $farm]),
            ],
            'urls' => [
                'features' => route('farms.map.features', $farm),
                'land_units' => route('farms.land-units.store', $farm),
                'land_units_import' => route('farms.land-units.import', $farm),
                'plants' => route('farms.plants.store', $farm),
                'plants_select' => route('farms.plants.select', $farm),
                'plants_bulk' => route('farms.plants.bulk', $farm),
                'desuckerings' => route('farms.desuckerings.store', $farm),
                'plants_move' => route('farms.plants.move', $farm),
                'grid' => route('farms.plants.grid', $farm),
                'import' => route('farms.plants.import', $farm),
                'import_template' => route('farms.plants.import-template', $farm),
                'labels' => route('farms.labels', $farm),
                'irrigation_assets' => route('farms.irrigation-assets.store', $farm),
                'stage_observations' => route('farms.stage-observations.store', $farm),
                'fertilizer_applications' => route('farms.fertilizer-applications.store', $farm),
                'waterings' => route('farms.waterings.store', $farm),
                'tasks' => route('farms.tasks.store', $farm),
                'harvests' => route('farms.harvests.index', $farm),
                'harvests_page' => $this->allows($request, $farm, Permission::HarvestsView) ? route('farms.harvests.index', $farm) : null,
                'weather' => $this->allows($request, $farm, Permission::WeatherView) ? route('farms.weather', $farm) : null,
                'outline' => route('farms.outline.update', $farm),
                'outline_import' => route('farms.outline.import', $farm),
                'map_lock' => route('farms.map-lock.update', $farm),
                ...(app(Entitlements::class)->enabled($farm, FeatureCode::SatelliteImagery) && $this->allows($request, $farm, Permission::ImageryView)
                    ? ['imagery' => route('farms.imagery', $farm), 'imagery_layer' => route('farms.map.imagery', $farm)]
                    : ['imagery' => null, 'imagery_layer' => null]),
                'fruit' => Gate::allows('viewFruit', [Fruit::class, $farm]) ? route('farms.fruit.index', $farm) : null,
                'fruit_counts' => route('farms.fruit-counts.store', $farm),
                'cases' => route('farms.cases.index', $farm),
                'tests_layer' => Gate::allows('viewFarm', [LabTest::class, $farm]) ? route('farms.map.tests', $farm) : null,
                'health_layer' => route('farms.map.health', $farm),
                'warehouses_manage' => Gate::allows('create', Warehouse::class) && app(AccessManager::class)->opensPanel($request->user(), $organization) ? url("/org/{$organization->slug}/warehouses/create") : null,
                'farms' => route('farms.index'),
            ],
        ]);
    }

    private function allows(Request $request, Farm $farm, Permission $permission): bool
    {
        /** @var User $user */
        $user = $request->user();

        return $user->is_platform_admin || app(AccessManager::class)->canOnFarm($user, $farm, $permission);
    }

    public function features(Farm $farm, MapPresenter $presenter): JsonResponse
    {
        return response()->json($presenter->features($farm));
    }
}

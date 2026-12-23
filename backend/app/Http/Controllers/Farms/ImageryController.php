<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Models\Farm;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Imagery\Jobs\RefreshFarmImagery;
use App\Domains\Imagery\Models\ImageryOverlay;
use App\Domains\Imagery\Models\ImageryScene;
use App\Domains\Imagery\Services\FarmImagery;
use App\Domains\Imagery\Services\ImageryRefresher;
use App\Domains\Imagery\Services\WeakSpots;
use App\Domains\Reports\Reports\ImageryReport;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Satellite imagery of a farm: the vegetation page, the map layer and the overlay images. */
class ImageryController extends Controller
{
    public function __construct(private readonly Entitlements $entitlements) {}

    public function show(Request $request, Farm $farm, FarmImagery $imagery, ImageryRefresher $refresher): Response
    {
        Gate::authorize('view', $farm);
        $enabled = $this->enabled($farm);
        $filters = $request->validate(['index' => ['nullable', 'in:'.implode(',', config('imagery.indices'))]]);
        $today = CarbonImmutable::now($farm->timezone ?: 'Asia/Aden');

        return Inertia::render('Imagery/Show', [
            'farm' => [
                'id' => $farm->id, 'name' => $farm->name,
                'map_url' => route('farms.map', $farm), 'imagery_url' => route('farms.imagery', $farm),
            ],
            'enabled' => $enabled,
            'has_areas' => $enabled && $refresher->areas($farm) !== [],
            'checked_at' => $farm->imagery_checked_at?->toIso8601String(),
            'index' => $filters['index'] ?? 'ndvi',
            'indices' => config('imagery.indices'),
            'legends' => $imagery->legends(),
            'scenes' => $enabled ? $imagery->scenes($farm) : [],
            'areas' => $enabled ? $imagery->areas($farm) : [],
            'alerts' => $enabled ? $imagery->alerts($farm, Gate::allows('report', [HealthCase::class, $farm])) : [],
            'report' => $enabled ? ImageryReport::compute($farm, $today->subMonths(11)->startOfMonth()->toDateString(), $today->toDateString(), $filters['index'] ?? 'ndvi') : null,
            'limits' => ['max_area_cloud' => (int) config('imagery.max_area_cloud'), 'drop_pct' => (int) config('imagery.alert.drop_pct')],
            'urls' => [
                'refresh' => $enabled && Gate::allows('update', $farm) ? route('farms.imagery.refresh', $farm) : null,
            ],
        ]);
    }

    /** Scenes and overlays for the map's imagery layer. */
    public function layer(Farm $farm, FarmImagery $imagery): JsonResponse
    {
        Gate::authorize('view', $farm);
        abort_unless($this->enabled($farm), 403);

        return response()->json(['scenes' => $imagery->scenes($farm), 'legends' => $imagery->legends()]);
    }

    /** Weak spots of one index in one image, for the outlines on the map. */
    public function weakSpots(Request $request, Farm $farm, ImageryScene $scene, WeakSpots $spots): JsonResponse
    {
        abort_unless($scene->farm_id === $farm->id, 404);
        Gate::authorize('view', $farm);
        abort_unless($this->enabled($farm), 403);
        $data = $request->validate(['index' => ['required', 'in:'.implode(',', config('imagery.indices'))]]);

        return response()->json(['spots' => $spots->forScene($farm, $scene, $data['index'], Gate::allows('report', [HealthCase::class, $farm]))]);
    }

    public function overlay(Farm $farm, ImageryOverlay $overlay): StreamedResponse
    {
        abort_unless($overlay->farm_id === $farm->id, 404);
        Gate::authorize('view', $farm);
        abort_unless($this->enabled($farm), 403);

        return Storage::disk((string) config('imagery.disk'))->response($overlay->path, null, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=604800, immutable',
        ]);
    }

    /** Look for new scenes now (managers). */
    public function refresh(Farm $farm): JsonResponse
    {
        Gate::authorize('update', $farm);
        abort_unless($this->enabled($farm), 403);
        RefreshFarmImagery::dispatch($farm->id);

        return response()->json(['message' => __('web.imagery.refresh_queued')], 202);
    }

    private function enabled(Farm $farm): bool
    {
        return $this->entitlements->enabled($farm, FeatureCode::SatelliteImagery);
    }
}

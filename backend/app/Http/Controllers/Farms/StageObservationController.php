<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Calendar\Models\StageObservation;
use App\Domains\Calendar\Services\StageRecorder;
use App\Domains\Farms\Models\Farm;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class StageObservationController extends Controller
{
    public function store(Request $request, Farm $farm, StageRecorder $recorder): JsonResponse
    {
        Gate::authorize('record', [StageObservation::class, $farm]);

        $data = $request->validate([
            'observed_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$farm->today()->toDateString()],
            'growth_stage_id' => ['required', 'uuid'],
            'crop_id' => ['nullable', 'uuid'],
            'crop_variety_id' => ['nullable', 'uuid'],
            'land_unit_id' => ['nullable', 'uuid'],
            'plant_ids' => ['nullable', 'array', 'max:20000'],
            'plant_ids.*' => ['uuid'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $observation = $recorder->record($farm, $data);

        return response()->json(['observation' => [
            'id' => $observation->id,
            'deviation_days' => $observation->deviation_days,
            'expected_from' => $observation->expected_from?->toDateString(),
            'expected_to' => $observation->expected_to?->toDateString(),
            'plant_count' => $observation->plant_count,
        ]], 201);
    }
}

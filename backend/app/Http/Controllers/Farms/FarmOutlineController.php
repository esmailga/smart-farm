<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Services\FarmOutline;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Drawing, importing and removing the farm's outline. */
class FarmOutlineController extends Controller
{
    public function update(Request $request, Farm $farm, FarmOutline $outline): JsonResponse
    {
        Gate::authorize('update', $farm);
        if ($farm->map_locked) {
            throw ValidationException::withMessages(['geometry' => __('messages.map_locked_outline')]);
        }
        $data = $request->validate(['geometry' => ['present', 'nullable', 'array']]);
        $farm = $outline->set($farm, $data['geometry']);

        return response()->json(['area_m2' => $farm->area_m2 !== null ? (float) $farm->area_m2 : null]);
    }

    public function import(Request $request, Farm $farm, FarmOutline $outline): JsonResponse
    {
        Gate::authorize('update', $farm);
        if ($farm->map_locked && $request->boolean('commit')) {
            throw ValidationException::withMessages(['geometry' => __('messages.map_locked_outline')]);
        }
        $data = $request->validate(['file' => ['required', 'file', 'max:10240'], 'commit' => ['sometimes', 'boolean']]);
        $shape = $outline->fromFile($data['file']);
        if (! $request->boolean('commit')) {
            return response()->json(['pieces' => $shape['pieces'], 'area_m2' => $shape['area_m2'], 'geometry' => $shape['geometry']]);
        }
        $farm = $outline->set($farm, $shape['geometry']);

        return response()->json(['area_m2' => (float) $farm->area_m2], 201);
    }
}

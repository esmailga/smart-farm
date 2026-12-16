<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Farms\Models\Farm;
use App\Domains\Harvest\Models\HarvestPlan;
use App\Domains\Harvest\Services\HarvestPlanner;
use App\Domains\Inventory\Models\Harvest;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Harvest plans (and repeating qat cuts) per area, with a harvest task for the picking crew. */
class HarvestPlanController extends Controller
{
    public function store(Request $request, Farm $farm, HarvestPlanner $planner): JsonResponse
    {
        Gate::authorize('plan', [Harvest::class, $farm]);
        $data = $request->validate([
            'land_unit_id' => ['required', 'uuid'],
            'crop_id' => ['nullable', 'uuid'],
            'crop_variety_id' => ['nullable', 'uuid'],
            'planned_on' => ['required', 'date_format:Y-m-d'],
            'expected_kg' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'avg_fruit_g' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'repeat_every_days' => ['nullable', 'integer', 'min:7', 'max:365'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'crew' => ['nullable', 'array', 'max:200'],
            'crew.*' => ['uuid'],
        ]);
        $plan = $planner->plan($farm, $data, $data['crew'] ?? [], $request->user());

        return response()->json(['plan' => ['id' => $plan->id, 'expected_kg' => $plan->expected_kg !== null ? (float) $plan->expected_kg : null]], 201);
    }

    /** Sends (or adds workers to) the plan's harvest task. */
    public function task(Request $request, Farm $farm, HarvestPlan $plan, HarvestPlanner $planner): JsonResponse
    {
        Gate::authorize('plan', [Harvest::class, $farm]);
        abort_unless($plan->farm_id === $farm->id, 404);
        $data = $request->validate(['crew' => ['required', 'array', 'min:1', 'max:200'], 'crew.*' => ['uuid']]);
        $task = $planner->sendTask($plan, $data['crew'], $request->user());

        return response()->json(['task' => ['id' => $task->id]]);
    }

    public function cancel(Farm $farm, HarvestPlan $plan, HarvestPlanner $planner): JsonResponse
    {
        Gate::authorize('plan', [Harvest::class, $farm]);
        abort_unless($plan->farm_id === $farm->id, 404);
        $planner->cancel($plan);

        return response()->json(['ok' => true]);
    }
}

<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Calendar\Services\CropCalendars;
use App\Domains\Calendar\Services\CropCycle;
use App\Domains\Calendar\Services\CropCycles;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use App\Domains\Irrigation\Enums\IrrigationMethod;
use App\Domains\Irrigation\Models\IrrigationAsset;
use App\Domains\Irrigation\Models\IrrigationPlan;
use App\Domains\Irrigation\Models\IrrigationPlanLine;
use App\Domains\Irrigation\Models\Watering;
use App\Domains\Irrigation\Services\IrrigationSchedule;
use App\Domains\Irrigation\Services\WateringRecorder;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Waterings recorded from the farm map (on the web and on the phone). */
class WateringController extends Controller
{
    public function store(Request $request, Farm $farm, WateringRecorder $recorder): JsonResponse
    {
        Gate::authorize('record', [Watering::class, $farm]);

        $data = $request->validate([
            'irrigation_plan_line_id' => ['nullable', 'uuid'],
            'land_unit_id' => ['nullable', 'uuid'],
            'plant_ids' => ['nullable', 'array', 'max:5000'],
            'plant_ids.*' => ['uuid'],
            'irrigation_asset_id' => ['nullable', 'uuid'],
            'method' => ['nullable', 'string', 'in:'.implode(',', array_column(IrrigationMethod::cases(), 'value'))],
            // "Today" on the farm, which can be a day ahead of the server.
            'watered_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$farm->today()->toDateString()],
            'hours' => ['nullable', 'numeric', 'min:0', 'max:240'],
            'litres' => ['nullable', 'numeric', 'min:0', 'max:1000000000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $watering = $recorder->record($farm, $data);

        return response()->json(['watering' => ['id' => $watering->id]], 201);
    }

    /** What the map's watering dialog needs: the farm's active plans (today's line marked), methods and water sources. */
    public static function options(Farm $farm): array
    {
        $crops = app(CropCatalogue::class)->byId($farm->organization_id);
        $schedule = app(IrrigationSchedule::class);
        $calendars = app(CropCalendars::class);
        $cycles = app(CropCycles::class);
        $today = CarbonImmutable::now($farm->timezone ?: config('app.timezone'))->startOfDay();

        $areas = self::cropAreas($farm);
        $plans = IrrigationPlan::query()->where('farm_id', $farm->id)->where('is_active', true)
            ->with(['lines.stage', 'lines.source', 'landUnit'])->orderBy('name')->get()
            ->map(function (IrrigationPlan $plan) use ($farm, $areas, $crops, $schedule, $calendars, $cycles, $today) {
                $units = $plan->land_unit_id ? $schedule->below([$plan->land_unit_id]) : null;
                $calendar = $calendars->for($farm, $plan->crop_id, $plan->crop_variety_id);
                $current = [];
                foreach ($calendar ? $cycles->on($farm, $calendar, $plan->crop_id, $plan->crop_variety_id, $today, $units)
                    : [new CropCycle(null, null, $cycles->plantedDates($farm, $plan->crop_id, $plan->crop_variety_id, $units))] as $cycle) {
                    $stages = $calendar ? $cycles->expected($calendar, $cycle, $today)->pluck('growth_stage_id')->all() : [];
                    $current = [...$current, ...$schedule->linesFor($plan, $stages, $cycle->plantedDates, $today)->pluck('id')];
                }

                return [
                    'id' => $plan->id,
                    'name' => $plan->name,
                    'crop' => $crops[$plan->crop_id]['name'] ?? null,
                    'land_unit_id' => $plan->land_unit_id,
                    'area_id' => $plan->land_unit_id ?? $areas($plan->crop_id, $plan->crop_variety_id),
                    'lines' => $plan->lines->map(fn (IrrigationPlanLine $line) => [
                        'id' => $line->id,
                        'method' => $line->method->value,
                        'stage' => $line->stage?->name,
                        'summary' => $line->summary(),
                        'irrigation_asset_id' => $line->irrigation_asset_id,
                        'hours' => $line->hours !== null ? (float) $line->hours : null,
                        'due_now' => in_array($line->id, $current, true),
                    ])->values()->all(),
                ];
            })->values()->all();

        return [
            'plans' => $plans,
            'methods' => array_map(fn (IrrigationMethod $m) => ['value' => $m->value, 'label' => $m->getLabel()], IrrigationMethod::cases()),
            'sources' => IrrigationAsset::query()->where('farm_id', $farm->id)->whereIn('type', ['well', 'pump', 'tank'])->orderBy('name')->get()
                ->map(fn (IrrigationAsset $a) => ['value' => $a->id, 'label' => $a->name])->all(),
        ];
    }

    /**
     * Finds the smallest area that holds all of a crop on the farm, for plans without an area of
     * their own. Null when the crop grows in separate places, or outside every area.
     *
     * @return Closure(string, ?string): ?string
     */
    private static function cropAreas(Farm $farm): Closure
    {
        $parents = DB::table('land_units')->where('farm_id', $farm->id)->whereNull('deleted_at')->pluck('parent_id', 'id');
        $placed = DB::table('plants')->where('farm_id', $farm->id)->whereNull('deleted_at')->whereNotIn('status', ['dead', 'removed'])
            ->distinct()->get(['crop_id', 'crop_variety_id', 'land_unit_id'])
            ->concat(DB::table('land_units')->where('farm_id', $farm->id)->whereNull('deleted_at')->whereNotNull('crop_id')->get(['crop_id', 'crop_variety_id', 'id as land_unit_id']));
        $path = function (?string $id) use ($parents): array {
            for ($path = []; $id !== null && $parents->has($id) && ! in_array($id, $path, true); $id = $parents[$id]) {
                $path[] = $id;
            }

            return $path;
        };

        return function (string $cropId, ?string $varietyId) use ($placed, $path): ?string {
            $paths = $placed->where('crop_id', $cropId)->when($varietyId, fn ($p) => $p->where('crop_variety_id', $varietyId))
                ->pluck('land_unit_id')->unique()->map($path)->values()->all();

            return $paths === [] ? null : (array_values(count($paths) === 1 ? $paths[0] : array_intersect(...$paths))[0] ?? null);
        };
    }
}

<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Calendar\Services\CropCalendars;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Plant;
use App\Domains\Fertilization\Enums\ApplicationMethod;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Fertilization\Models\FertilizationPlanAmount;
use App\Domains\Fertilization\Models\FertilizationPlanLine;
use App\Domains\Fertilization\Models\FertilizerApplication;
use App\Domains\Fertilization\Services\FertilizerRecorder;
use App\Domains\Inventory\Enums\ItemType;
use App\Domains\Inventory\Models\InventoryItem;
use App\Filament\Concerns\InventorySchema;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Fertilizer applications recorded from the farm map. */
class FertilizerApplicationController extends Controller
{
    public function store(Request $request, Farm $farm, FertilizerRecorder $recorder): JsonResponse
    {
        Gate::authorize('record', [FertilizerApplication::class, $farm]);

        $data = $request->validate([
            'fertilization_plan_line_id' => ['nullable', 'uuid'],
            'item_id' => ['nullable', 'uuid'],
            'method' => ['nullable', 'string'],
            'warehouse_id' => ['required', 'uuid'],
            'applied_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'areas' => ['required', 'array', 'min:1', 'max:500'],
            'areas.*.land_unit_id' => ['nullable', 'uuid'],
            'areas.*.quantity' => ['nullable', 'numeric', 'min:0', 'max:1000000000'],
            'areas.*.unit' => ['required', 'string', 'max:16'],
        ]);

        $application = $recorder->record($farm, $data);

        return response()->json(['application' => ['id' => $application->id, 'areas' => $application->areas()->count()]], 201);
    }

    /** What the map's fertilizer dialog needs: the farm's active plans (lines due now first), fertilizers and units. */
    public static function options(Farm $farm): array
    {
        $catalogue = app(CropCatalogue::class);
        $crops = $catalogue->byId($farm->organization_id);
        $calendars = app(CropCalendars::class);
        $today = CarbonImmutable::today();

        $plans = FertilizationPlan::query()->where('farm_id', $farm->id)->where('is_active', true)
            ->with(['lines.item', 'lines.stage', 'lines.amounts'])->orderBy('name')->get()
            ->map(function (FertilizationPlan $plan) use ($farm, $crops, $calendars, $today) {
                $due = [];
                $calendar = $calendars->for($farm, $plan->crop_id, $plan->crop_variety_id);
                if ($calendar) {
                    $planted = Plant::query()->where('farm_id', $farm->id)->where('crop_id', $plan->crop_id)->whereNotNull('planted_at')->limit(5000)->pluck('planted_at');
                    $reference = $calendars->referenceDate($calendar, $farm, $today, $planted);
                    $due = $calendars->expectedOn($calendar, $today, $reference)->pluck('growth_stage_id')->all();
                }

                return [
                    'id' => $plan->id,
                    'name' => $plan->name,
                    'crop' => $crops[$plan->crop_id]['name'] ?? null,
                    'approval' => $plan->approvalState(),
                    'lines' => $plan->lines->map(fn (FertilizationPlanLine $line) => [
                        'id' => $line->id,
                        'item_id' => $line->item_id,
                        'item' => $line->item?->name,
                        'method' => $line->method->value,
                        'stage' => $line->stage?->name,
                        'timing' => $line->timing,
                        'due_now' => $line->growth_stage_id !== null && in_array($line->growth_stage_id, $due, true),
                        'amounts' => $line->amounts->map(fn (FertilizationPlanAmount $a) => [
                            'land_unit_id' => $a->land_unit_id, 'quantity' => (float) $a->quantity, 'unit' => $a->unit,
                        ])->values()->all(),
                    ])->values()->all(),
                ];
            })->values()->all();

        return [
            'plans' => $plans,
            'items' => InventoryItem::query()->where('type', ItemType::Fertilizer)->where('is_active', true)->orderBy('name')->get()
                ->map(fn (InventoryItem $i) => ['value' => $i->id, 'label' => $i->name, 'dimension' => $i->dimension->value, 'default_unit' => $i->default_unit])->all(),
            'methods' => array_map(fn (ApplicationMethod $m) => ['value' => $m->value, 'label' => $m->getLabel()], ApplicationMethod::cases()),
            'units' => [
                'mass' => collect(InventorySchema::units('mass'))->map(fn ($label, $code) => ['value' => $code, 'label' => $label])->values()->all(),
                'volume' => collect(InventorySchema::units('volume'))->map(fn ($label, $code) => ['value' => $code, 'label' => $label])->values()->all(),
            ],
        ];
    }
}

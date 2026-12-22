<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Season;
use App\Domains\Harvest\Enums\FlushTrigger;
use App\Domains\Harvest\Enums\HarvestPlanStatus;
use App\Domains\Harvest\Models\HarvestPlan;
use App\Domains\Harvest\Services\HarvestLots;
use App\Domains\Inventory\Enums\MovementType;
use App\Domains\Inventory\Models\Harvest;
use App\Domains\Inventory\Models\HarvestGrade;
use App\Domains\Inventory\Models\HarvestLot;
use App\Domains\Inventory\Models\StockMovement;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\HarvestRecorder;
use App\Domains\Reports\Reports\HarvestSummaryReport;
use App\Domains\Reports\Reports\YieldReport;
use App\Domains\Tasks\Services\TaskBoard;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Concerns\InventorySchema;
use App\Http\Controllers\Controller;
use App\Http\Presenters\MapPresenter;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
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
            ->with(['lots.grade', 'lots.warehouse', 'landUnit', 'plan'])
            ->orderByDesc('harvested_on')->orderByDesc('created_at')
            ->limit(200)->get();

        return Inertia::render('Harvests/Index', [
            'farm' => ['id' => $farm->id, 'name' => $farm->name, 'map_url' => route('farms.map', $farm)],
            'period' => $period,
            'summary' => HarvestSummaryReport::summarize($farm->id, $farm->organization_id, $period, true),
            'plans' => $this->plans($farm, $crops),
            'planForm' => Gate::allows('plan', [Harvest::class, $farm]) ? [
                'areas' => LandUnit::query()->where('farm_id', $farm->id)->orderBy('name')->get(['id', 'name'])
                    ->map(fn (LandUnit $u) => ['value' => $u->id, 'label' => $u->name])->all(),
                'crops' => $catalogue->options($farm->organization_id),
                'crew' => app(TaskBoard::class)->workers($farm)->map(fn ($u) => ['value' => $u->id, 'label' => $u->name])->all(),
            ] : null,
            'can' => [
                'correct' => Gate::allows('correct', [Harvest::class, $farm]),
                'plan' => Gate::allows('plan', [Harvest::class, $farm]),
            ],
            'urls' => [
                'plans' => route('farms.harvest-plans.store', $farm),
                'yield' => route('farms.harvests.yield', $farm),
                'fruit' => $entitlements->enabled($farm, FeatureCode::FruitTracking) ? route('farms.fruit.index', $farm) : null,
            ],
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
                    'cut_number' => $harvest->cut_number,
                    'flush_trigger' => $harvest->flush_trigger?->getLabel(),
                    'cancelled' => $harvest->cancelled_at !== null,
                    'cancel_reason' => $harvest->cancel_reason,
                    'cancel_url' => route('farms.harvests.cancel', ['farm' => $harvest->farm_id, 'harvest' => $harvest->id]),
                    'planned' => $harvest->plan ? ['planned_on' => $harvest->plan->planned_on->toDateString(), 'expected_kg' => $harvest->plan->expected_kg !== null ? (float) $harvest->plan->expected_kg : null] : null,
                    'lots' => $harvest->lots->map(fn (HarvestLot $lot) => [
                        'id' => $lot->id,
                        'url' => route('farms.lots.show', ['farm' => $harvest->farm_id, 'lot' => $lot->id]),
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
            'harvest_plan_id' => ['nullable', 'uuid'],
            'flush_trigger' => ['nullable', Rule::enum(FlushTrigger::class)],
            'bunch_stems' => ['nullable', 'boolean'],
            'stems' => ['nullable', 'array', 'max:500'],
            'stems.*.id' => ['required', 'uuid', 'distinct'],
            'stems.*.bunch_weight_kg' => ['nullable', 'numeric', 'gt:0', 'max:200'],
            'lots' => ['required', 'array', 'min:1', 'max:20'],
            'lots.*.sold_to' => ['nullable', 'string', 'max:255'],
            'lots.*.sale_price' => ['nullable', 'numeric', 'min:0', 'max:1000000000000'],
            'lots.*.harvest_grade_id' => ['nullable', 'uuid'],
            'lots.*.quantity' => ['required', 'numeric', 'gt:0', 'max:100000000'],
            'lots.*.unit' => ['required', 'string', 'max:32'],
            'lots.*.warehouse_id' => ['required', 'uuid'],
        ]);

        // Selling straight from the harvest dialog needs the selling permission.
        $sells = collect($data['lots'])->contains(fn (array $lot) => ! empty($lot['sold_to']));
        abort_if($sells && Gate::denies('sellLot', [Harvest::class, $farm]), 403);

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
            'plans' => HarvestPlan::query()->where('farm_id', $farm->id)->where('status', HarvestPlanStatus::Planned)
                ->with('landUnit')->orderBy('planned_on')->limit(100)->get()
                ->map(fn (HarvestPlan $p) => [
                    'value' => $p->id, 'land_unit_id' => $p->land_unit_id, 'crop_id' => $p->crop_id,
                    'label' => trim(($p->landUnit?->name ?? '').' · '.$p->planned_on->toDateString(), ' ·'),
                ])->all(),
            'flush_triggers' => collect(FlushTrigger::options())->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values()->all(),
            'can_sell' => Gate::allows('sellLot', [Harvest::class, $farm]),
        ];
    }

    /** Cancels a harvest logged by mistake: its stock is taken back out. */
    public function cancel(Request $request, Farm $farm, Harvest $harvest, HarvestLots $lots): JsonResponse
    {
        Gate::authorize('correct', [Harvest::class, $farm]);
        abort_unless($harvest->farm_id === $farm->id, 404);
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $lots->cancel($harvest, $data['reason'], $request->user());

        return response()->json(['ok' => true]);
    }

    /** A lot's page: where it came from and where it went. */
    public function lot(Farm $farm, HarvestLot $lot, HarvestLots $lots, CropCatalogue $catalogue): Response
    {
        abort_unless($lots->farmOf($lot)->id === $farm->id, 404);
        Gate::authorize('view', $farm);
        $trace = $lots->trace($lot);
        /** @var Harvest $harvest */
        $harvest = $trace['harvest'];
        $crop = $catalogue->byId($farm->organization_id)->get($harvest->crop_id);
        $lot->load(['grade', 'warehouse']);
        /** @var User $user */
        $user = auth()->user();
        $seesPrices = $user->is_platform_admin
            || app(AccessManager::class)->can($user, Organization::query()->findOrFail($farm->organization_id), Permission::SalesViewPrices);

        return Inertia::render('Harvests/Lot', [
            'farm' => ['id' => $farm->id, 'name' => $farm->name, 'map_url' => route('farms.map', $farm), 'harvests_url' => route('farms.harvests.index', $farm)],
            'lot' => [
                'id' => $lot->id,
                'code' => $lot->code,
                'grade' => $lot->grade?->name,
                'quantity' => (float) $lot->quantity,
                'unit' => $lot->unit,
                'unit_symbol' => InventorySchema::symbol($lot->unit),
                'kg' => (float) $lot->quantity_base,
                'remaining_kg' => (float) (string) $trace['remaining'],
                'warehouse' => $lot->warehouse->name,
            ],
            'harvest' => [
                'harvested_on' => $harvest->harvested_on->toDateString(),
                'crop' => $crop ? ['code' => $crop['code'], 'name' => $crop['name'], 'image_url' => $crop['image_url']] : null,
                'variety' => $harvest->crop_variety_id ? (collect($crop['varieties'] ?? [])->firstWhere('id', $harvest->crop_variety_id)['name'] ?? null) : null,
                'land_unit' => $harvest->landUnit?->name,
                'plant_count' => $harvest->plant_count,
                'cut_number' => $harvest->cut_number,
                'cancelled' => $harvest->cancelled_at !== null,
                'cancel_reason' => $harvest->cancel_reason,
                'notes' => $harvest->notes,
            ],
            'plants' => $trace['plants']->map(fn ($p) => [
                'tag_code' => $p->tag_code, 'row_no' => $p->row_no, 'position_no' => $p->position_no,
                'url' => route('farms.plants.show', ['farm' => $farm, 'plant' => $p->id]),
            ])->all(),
            'movements' => $trace['movements']->map(fn (StockMovement $m) => [
                'id' => $m->id,
                'type' => $m->type->getLabel(),
                'in' => (float) $m->quantity_base > 0,
                'quantity' => (float) $m->quantity,
                'unit' => InventorySchema::symbol($m->unit),
                'kg' => abs((float) $m->quantity_base),
                'occurred_at' => $m->occurred_at->toIso8601String(),
                'counterparty' => $m->counterparty,
                'total_price' => $m->total_price !== null && $seesPrices ? (float) $m->total_price : null,
                'currency' => $m->currency,
                'notes' => $m->notes,
            ])->all(),
            'options' => [
                'out_types' => collect(HarvestLots::OUT_TYPES)
                    ->filter(fn (MovementType $t) => Gate::allows($t === MovementType::Sale ? 'sellLot' : 'adjustLot', [Harvest::class, $farm]))
                    ->values()->map(fn (MovementType $t) => ['value' => $t->value, 'label' => $t->getLabel()])->all(),
                'units' => collect(InventorySchema::units('mass'))->map(fn ($label, $code) => ['value' => $code, 'label' => $label])->values()->all(),
            ],
            'can' => [
                'move' => $harvest->cancelled_at === null && Gate::allows('moveLot', [Harvest::class, $farm]),
                'correct' => $harvest->cancelled_at === null && Gate::allows('correct', [Harvest::class, $farm]),
            ],
            'urls' => [
                'out' => route('farms.lots.out', ['farm' => $farm, 'lot' => $lot->id]),
                'correct' => route('farms.lots.correct', ['farm' => $farm, 'lot' => $lot->id]),
            ],
        ]);
    }

    /** Sells, spoils or uses part of a lot; the movement keeps the lot code. */
    public function lotOut(Request $request, Farm $farm, HarvestLot $lot, HarvestLots $lots): JsonResponse
    {
        abort_unless($lots->farmOf($lot)->id === $farm->id, 404);
        $data = $request->validate([
            'type' => ['required', Rule::in(array_map(fn (MovementType $t) => $t->value, HarvestLots::OUT_TYPES))],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:100000000'],
            'unit' => ['required', 'string', 'max:32'],
            'occurred_at' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'counterparty' => ['nullable', 'string', 'max:255'],
            'total_price' => ['nullable', 'numeric', 'min:0', 'max:1000000000000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        Gate::authorize($data['type'] === MovementType::Sale->value ? 'sellLot' : 'adjustLot', [Harvest::class, $farm]);
        if (! empty($data['occurred_at'])) {
            $data['occurred_at'] = Carbon::parse($data['occurred_at'])->setTimeFrom(now());
        }
        $movement = $lots->takeOut($lot, $data);

        return response()->json(['movement' => ['id' => $movement->id]], 201);
    }

    /** Sets a lot to the weight actually found; the difference is a stock adjustment. */
    public function correctLot(Request $request, Farm $farm, HarvestLot $lot, HarvestLots $lots): JsonResponse
    {
        abort_unless($lots->farmOf($lot)->id === $farm->id, 404);
        Gate::authorize('correct', [Harvest::class, $farm]);
        $data = $request->validate([
            'quantity' => ['required', 'numeric', 'gt:0', 'max:100000000'],
            'unit' => ['required', 'string', 'max:32'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);
        $lots->correct($lot, $data['quantity'], $data['unit'], $data['reason'] ?? null, $request->user());

        return response()->json(['ok' => true]);
    }

    /** Yield by area, crop, variety and season, with expected against actual. */
    public function yield(Request $request, Farm $farm, Entitlements $entitlements): Response
    {
        Gate::authorize('view', $farm);
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'season_id' => ['nullable', 'uuid'],
        ]);
        if (empty($filters['season_id'])) {
            $filters['from'] ??= now()->startOfYear()->toDateString();
            $filters['to'] ??= now()->toDateString();
        }

        return Inertia::render('Harvests/Yield', [
            'farm' => ['id' => $farm->id, 'name' => $farm->name, 'map_url' => route('farms.map', $farm), 'harvests_url' => route('farms.harvests.index', $farm)],
            'filters' => ['from' => $filters['from'] ?? null, 'to' => $filters['to'] ?? null, 'season_id' => $filters['season_id'] ?? null],
            'seasons' => Season::query()->where(fn ($q) => $q->where('farm_id', $farm->id)->orWhereNull('farm_id'))
                ->orderByDesc('starts_on')->get(['id', 'name'])->map(fn (Season $s) => ['value' => $s->id, 'label' => $s->name])->all(),
            'report' => YieldReport::compute($farm, $filters, $entitlements->enabled($farm, FeatureCode::AnalyticsAdvanced)),
        ]);
    }

    /**
     * Open and recent plans with expected and actual yield.
     *
     * @return list<array<string, mixed>>
     */
    private function plans(Farm $farm, Collection $crops): array
    {
        $plans = HarvestPlan::query()->where('farm_id', $farm->id)
            ->where(fn ($q) => $q->where('status', HarvestPlanStatus::Planned)->orWhere('planned_on', '>=', now()->subDays(60)->toDateString()))
            ->with(['landUnit', 'task.assignees.user'])
            ->withSum(['harvests as actual_kg' => fn ($q) => $q->whereNull('cancelled_at')->join('harvest_lots', 'harvest_lots.harvest_id', '=', 'harvests.id')], 'harvest_lots.quantity_base')
            ->orderByRaw("CASE WHEN status = 'planned' THEN 0 ELSE 1 END")->orderBy('planned_on')->limit(100)->get();

        return $plans->map(function (HarvestPlan $p) use ($crops) {
            $crop = $crops->get($p->crop_id);

            return [
                'id' => $p->id,
                'planned_on' => $p->planned_on->toDateString(),
                'land_unit' => $p->landUnit?->name,
                'crop' => $crop ? ['code' => $crop['code'], 'name' => $crop['name'], 'image_url' => $crop['image_url']] : null,
                'variety' => $p->crop_variety_id ? (collect($crop['varieties'] ?? [])->firstWhere('id', $p->crop_variety_id)['name'] ?? null) : null,
                'expected_kg' => $p->expected_kg !== null ? (float) $p->expected_kg : null,
                'expected_source' => $p->expected_source,
                'actual_kg' => $p->actual_kg !== null ? (float) $p->actual_kg : null,
                'repeat_every_days' => $p->repeat_every_days,
                'status' => $p->status->value,
                'status_label' => $p->status->getLabel(),
                'overdue' => $p->status === HarvestPlanStatus::Planned && $p->planned_on->isBefore(today()),
                'crew' => $p->task ? $p->task->assignees->map(fn ($a) => $a->user?->name)->filter()->values()->all() : [],
                'notes' => $p->notes,
                'urls' => [
                    'cancel' => route('farms.harvest-plans.cancel', ['farm' => $p->farm_id, 'plan' => $p->id]),
                    'task' => route('farms.harvest-plans.task', ['farm' => $p->farm_id, 'plan' => $p->id]),
                ],
            ];
        })->all();
    }
}

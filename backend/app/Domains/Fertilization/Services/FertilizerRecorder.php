<?php

namespace App\Domains\Fertilization\Services;

use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Fertilization\Enums\ApplicationMethod;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Fertilization\Models\FertilizationPlanLine;
use App\Domains\Fertilization\Models\FertilizerApplication;
use App\Domains\Health\Services\SafetyIntervals;
use App\Domains\Inventory\Enums\ItemType;
use App\Domains\Inventory\Enums\MovementType;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\InventoryLedger;
use App\Domains\Weather\Services\WeatherSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records a fertilizer application: the actual amount used in each section (or the whole
 * farm) comes out of one warehouse's stock. When it follows a plan line, the planned amount
 * of each section is kept next to the actual one.
 */
class FertilizerRecorder
{
    public function __construct(
        private readonly InventoryLedger $ledger,
        private readonly SafetyIntervals $safety,
    ) {}

    /**
     * @param array{
     *     fertilization_plan_line_id?: string|null, item_id?: string|null, method?: string|null, warehouse_id: string,
     *     applied_on: string, notes?: string|null,
     *     areas: list<array{land_unit_id?: string|null, quantity: numeric|string|null, unit: string}>
     * } $data
     */
    public function record(Farm $farm, array $data): FertilizerApplication
    {
        $appliedOn = CarbonImmutable::parse($data['applied_on'])->startOfDay();
        if ($appliedOn->isAfter($farm->today())) {
            throw ValidationException::withMessages(['applied_on' => __('messages.date_in_future')]);
        }

        $line = null;
        $plan = null;
        if (! empty($data['fertilization_plan_line_id'])) {
            $line = FertilizationPlanLine::query()->with('amounts')->find($data['fertilization_plan_line_id']);
            $plan = $line ? FertilizationPlan::query()->where('farm_id', $farm->id)->find($line->fertilization_plan_id) : null;
            if (! $line || ! $plan) {
                throw ValidationException::withMessages(['fertilization_plan_line_id' => __('messages.fertilizer_plan_not_found')]);
            }
        }

        $item = InventoryItem::query()->where('organization_id', $farm->organization_id)->where('type', ItemType::Fertilizer)
            ->find($line?->item_id ?? ($data['item_id'] ?? null))
            ?? throw ValidationException::withMessages(['item_id' => __('messages.fertilizer_item_required')]);
        $method = $line?->method ?? ApplicationMethod::tryFrom((string) ($data['method'] ?? ''))
            ?? throw ValidationException::withMessages(['method' => __('validation.required', ['attribute' => __('fields.application_method')])]);
        $warehouse = Warehouse::query()->where('organization_id', $farm->organization_id)->forFarm($farm->id)->find($data['warehouse_id'] ?? null)
            ?? throw ValidationException::withMessages(['warehouse_id' => __('messages.warehouse_not_available')]);

        $units = LandUnit::query()->where('farm_id', $farm->id)->pluck('id')->flip();
        $planned = $line?->amounts->keyBy(fn ($a) => $a->land_unit_id ?? 'farm');
        $areas = [];
        $seen = [];
        foreach (array_values($data['areas'] ?? []) as $i => $area) {
            $unitId = $area['land_unit_id'] ?? null;
            if ($unitId === null && $units->isNotEmpty()) {
                throw ValidationException::withMessages(["areas.{$i}.land_unit_id" => __('messages.fertilizer_choose_section')]);
            }
            if ($unitId !== null && ! $units->has($unitId)) {
                throw ValidationException::withMessages(["areas.{$i}.land_unit_id" => __('messages.fertilizer_area_not_on_farm')]);
            }
            $key = $unitId ?? 'farm';
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(["areas.{$i}.land_unit_id" => __('messages.fertilizer_area_twice')]);
            }
            $seen[$key] = true;
            $quantity = $area['quantity'] ?? null;
            if ($quantity === null || $quantity === '' || (is_numeric($quantity) && (float) $quantity === 0.0)) {
                continue; // not applied in this section
            }
            $areas[$i] = ['land_unit_id' => $unitId, 'quantity' => $quantity, 'unit' => $area['unit'] ?? $item->default_unit, 'planned' => $planned?->get($key)];
        }
        if ($areas === []) {
            throw ValidationException::withMessages(['areas' => __('messages.fertilizer_needs_amount')]);
        }

        $application = DB::transaction(function () use ($farm, $data, $plan, $line, $item, $method, $warehouse, $appliedOn, $areas): FertilizerApplication {
            $application = FertilizerApplication::query()->create([
                'organization_id' => $farm->organization_id,
                'farm_id' => $farm->id,
                'fertilization_plan_id' => $plan?->id,
                'fertilization_plan_line_id' => $line?->id,
                'item_id' => $item->id,
                'warehouse_id' => $warehouse->id,
                'method' => $method,
                'applied_on' => $appliedOn->toDateString(),
                'notes' => $data['notes'] ?? null,
                'created_by' => auth()->id(),
                // Applied today: the weather now; an earlier day: that day's weather.
                'weather' => app(WeatherSnapshot::class)->at($farm, $appliedOn->equalTo($farm->today()) ? now() : $appliedOn, ! $appliedOn->equalTo($farm->today())),
            ]);
            foreach ($areas as $i => $area) {
                try {
                    $movement = $this->ledger->record($warehouse, $item, MovementType::Usage, [
                        'quantity' => $area['quantity'],
                        'unit' => $area['unit'],
                        'farm_id' => $farm->id,
                        'occurred_at' => $appliedOn->setTimeFrom(now()),
                        'reference' => $plan?->name,
                        'notes' => $farm->name,
                    ], "areas.{$i}.quantity");
                } catch (ValidationException $e) {
                    $errors = $e->errors();
                    if (isset($errors['unit'])) {
                        throw ValidationException::withMessages(["areas.{$i}.unit" => $errors['unit']]);
                    }
                    throw $e;
                }
                $application->areas()->create([
                    'land_unit_id' => $area['land_unit_id'],
                    'quantity' => $movement->quantity,
                    'unit' => $movement->unit,
                    'planned_quantity' => $area['planned']?->quantity,
                    'planned_unit' => $area['planned']?->unit,
                    'stock_movement_id' => $movement->id,
                ]);
            }

            return $application;
        });
        // A fertilizer with a PHI or REI (for example one mixed with a pesticide) restricts the sections too.
        $this->safety->forFertilizer($application);

        return $application;
    }
}

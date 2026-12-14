<?php

namespace App\Domains\Inventory\Services;

use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Season;
use App\Domains\Inventory\Enums\MovementType;
use App\Domains\Inventory\Models\InventoryBalance;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\StockMovement;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Reference\Exceptions\UnitConversionException;
use App\Domains\Reference\Services\UnitConverter;
use App\Domains\Tenancy\Models\Organization;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The only writer of stock. Each movement locks its balance row, refuses to take
 * more than is there, and keeps a weighted average cost per warehouse and item:
 *
 *   purchase:  average = (stock x average + amount paid) / (stock + quantity)
 *   transfer:  the receiving warehouse takes the sending warehouse's average
 *   outgoing:  valued at the current average; the average does not change
 *   harvest / adjustment in: no cost; the average does not change
 *
 * Costs are in the organization's currency.
 */
class InventoryLedger
{
    private const SCALE = 6;

    public function __construct(private readonly UnitConverter $units) {}

    /**
     * @param  array{quantity: string|int|float, unit: string, occurred_at?: \DateTimeInterface|string|null, total_cost?: string|int|float|null,
     *     total_price?: string|int|float|null, counterparty?: string|null, reference?: string|null, notes?: string|null,
     *     farm_id?: string|null, transfer_id?: string|null, harvest_lot_id?: string|null}  $data
     */
    public function record(Warehouse $warehouse, InventoryItem $item, MovementType $type, array $data, string $field = 'quantity'): StockMovement
    {
        if ($warehouse->organization_id !== $item->organization_id) {
            throw ValidationException::withMessages(['item_id' => __('messages.inventory_other_organization')]);
        }

        $farmId = $data['farm_id'] ?? $warehouse->farm_id;
        $base = $this->toBase($item, (string) $data['quantity'], $data['unit'], $farmId, $field);
        if ($base->isLessThanOrEqualTo(0)) {
            throw ValidationException::withMessages([$field => __('messages.inventory_quantity_positive')]);
        }

        return DB::transaction(function () use ($warehouse, $item, $type, $data, $base, $farmId, $field): StockMovement {
            $balance = $this->lockBalance($warehouse, $item);
            $current = BigDecimal::of((string) $balance->quantity_base);
            $average = $balance->average_cost !== null ? BigDecimal::of((string) $balance->average_cost) : null;
            $signed = $type->direction() > 0 ? $base : $base->negated();
            $after = $current->plus($signed);

            if ($after->isNegative()) {
                throw ValidationException::withMessages([$field => __('messages.inventory_not_enough', [
                    'available' => (string) $current->toScale(3, RoundingMode::HalfUp)->strippedOfTrailingZeros(),
                    'unit' => $this->units->unit($item->baseUnit())->symbol,
                ])]);
            }

            $unitCost = null;
            $totalCost = null;
            if ($type->direction() > 0) {
                if (isset($data['total_cost']) && $data['total_cost'] !== '' && $data['total_cost'] !== null) {
                    $totalCost = BigDecimal::of((string) $data['total_cost']);
                    $unitCost = $totalCost->dividedBy($base, self::SCALE, RoundingMode::HalfUp);
                    if ($current->isZero()) {
                        $average = $unitCost;
                    } elseif ($average !== null) {
                        $average = $current->multipliedBy($average)->plus($totalCost)->dividedBy($after, self::SCALE, RoundingMode::HalfUp);
                    }
                }
            } elseif ($average !== null) {
                $unitCost = $average;
                $totalCost = $base->multipliedBy($average)->toScale(2, RoundingMode::HalfUp);
            }

            $totalPrice = isset($data['total_price']) && $data['total_price'] !== '' && $data['total_price'] !== null
                ? BigDecimal::of((string) $data['total_price']) : null;

            $balance->forceFill([
                'quantity_base' => (string) $after,
                'average_cost' => $average !== null ? (string) $average : null,
            ])->save();

            $occurredAt = Carbon::parse($data['occurred_at'] ?? now());
            $farm = $farmId ? Farm::query()->withoutGlobalScopes()->find($farmId) : null;

            /** @var Organization $organization */
            $organization = Organization::query()->findOrFail($warehouse->organization_id);

            return StockMovement::query()->create([
                'organization_id' => $warehouse->organization_id,
                'warehouse_id' => $warehouse->id,
                'item_id' => $item->id,
                'farm_id' => $farmId,
                'season_id' => $farm ? Season::forFarmOn($farm, $occurredAt)?->id : null,
                'type' => $type,
                'quantity' => (string) $data['quantity'],
                'unit' => $data['unit'],
                'quantity_base' => (string) $signed,
                'unit_cost' => $unitCost !== null ? (string) $unitCost : null,
                'total_cost' => $totalCost !== null ? (string) $totalCost->toScale(2, RoundingMode::HalfUp) : null,
                'unit_price' => $totalPrice !== null ? (string) $totalPrice->dividedBy($base, self::SCALE, RoundingMode::HalfUp) : null,
                'total_price' => $totalPrice !== null ? (string) $totalPrice->toScale(2, RoundingMode::HalfUp) : null,
                'currency' => $organization->currency ?? 'YER',
                'balance_after' => (string) $after,
                'occurred_at' => $occurredAt,
                'counterparty' => $data['counterparty'] ?? null,
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'transfer_id' => $data['transfer_id'] ?? null,
                'harvest_lot_id' => $data['harvest_lot_id'] ?? null,
                'equipment_id' => $data['equipment_id'] ?? null,
                'created_by' => auth()->id(),
            ]);
        });
    }

    /**
     * Moves stock between two warehouses of the organization at the sending warehouse's average cost.
     *
     * @param  array{quantity: string|int|float, unit: string, occurred_at?: \DateTimeInterface|string|null, reference?: string|null, notes?: string|null}  $data
     * @return array{out: StockMovement, in: StockMovement}
     */
    public function transfer(Warehouse $from, Warehouse $to, InventoryItem $item, array $data): array
    {
        if ($from->is($to)) {
            throw ValidationException::withMessages(['to_warehouse_id' => __('messages.inventory_same_warehouse')]);
        }
        if ($from->organization_id !== $to->organization_id) {
            throw ValidationException::withMessages(['to_warehouse_id' => __('messages.inventory_other_organization')]);
        }

        return DB::transaction(function () use ($from, $to, $item, $data): array {
            $transferId = (string) Str::uuid7();
            $out = $this->record($from, $item, MovementType::TransferOut, [...$data, 'transfer_id' => $transferId]);
            $in = $this->record($to, $item, MovementType::TransferIn, [
                ...$data,
                'transfer_id' => $transferId,
                'total_cost' => $out->total_cost,
            ]);

            return ['out' => $out, 'in' => $in];
        });
    }

    /** Quantity in the item's base unit. The unit must measure the same thing as the item (mass, volume, count). */
    public function toBase(InventoryItem $item, string $quantity, string $unit, ?string $farmId = null, string $field = 'quantity'): BigDecimal
    {
        if (! is_numeric($quantity)) {
            throw ValidationException::withMessages([$field => __('messages.inventory_quantity_positive')]);
        }
        try {
            $converted = $this->units->toBase($quantity, $unit, $item->organization_id, $farmId);
        } catch (UnitConversionException) {
            throw ValidationException::withMessages(['unit' => __('messages.inventory_wrong_unit')]);
        }
        if ($converted->baseUnitCode !== $item->baseUnit()) {
            throw ValidationException::withMessages(['unit' => __('messages.inventory_wrong_unit')]);
        }

        return BigDecimal::of($converted->baseValue);
    }

    private function lockBalance(Warehouse $warehouse, InventoryItem $item): InventoryBalance
    {
        DB::statement(
            'INSERT INTO inventory_balances (id, organization_id, warehouse_id, item_id, quantity_base, created_at, updated_at)
             VALUES (?, ?, ?, ?, 0, now(), now()) ON CONFLICT (warehouse_id, item_id) DO NOTHING',
            [(string) Str::uuid7(), $warehouse->organization_id, $warehouse->id, $item->id],
        );

        /** @var InventoryBalance */
        return InventoryBalance::query()->withoutGlobalScopes()
            ->where('warehouse_id', $warehouse->id)->where('item_id', $item->id)
            ->lockForUpdate()->firstOrFail();
    }
}

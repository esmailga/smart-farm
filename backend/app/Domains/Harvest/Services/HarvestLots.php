<?php

namespace App\Domains\Harvest\Services;

use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Services\PlantStems;
use App\Domains\Inventory\Enums\MovementType;
use App\Domains\Inventory\Models\Harvest;
use App\Domains\Inventory\Models\HarvestLot;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\StockMovement;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\InventoryLedger;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What happens to a harvest after it is logged: lots sold, spoiled or moved out of
 * stock (each movement keeps the lot code so it can be traced), a lot's quantity
 * corrected, or the whole harvest cancelled with its stock taken back out.
 */
class HarvestLots
{
    /** Ways a lot can leave stock from the lot page. */
    public const OUT_TYPES = [MovementType::Sale, MovementType::Spoilage, MovementType::Usage];

    public function __construct(private readonly InventoryLedger $ledger) {}

    /**
     * How much of the lot (base unit, kg) is still in stock: what came in, less what
     * left with this lot's code.
     */
    public function remaining(HarvestLot $lot): BigDecimal
    {
        $out = (string) StockMovement::query()->withoutGlobalScopes()
            ->where('harvest_lot_id', $lot->id)->where('quantity_base', '<', 0)->sum('quantity_base');
        $in = (string) StockMovement::query()->withoutGlobalScopes()
            ->where('harvest_lot_id', $lot->id)->where('quantity_base', '>', 0)->sum('quantity_base');

        return BigDecimal::of($in ?: '0')->plus(BigDecimal::of($out ?: '0'))->toScale(6, RoundingMode::HalfUp);
    }

    /**
     * Takes some of a lot out of stock: sold (with buyer and price), spoiled or used.
     *
     * @param  array{type: string, quantity: string|int|float, unit: string, occurred_at?: string|null,
     *     counterparty?: string|null, total_price?: string|int|float|null, reference?: string|null, notes?: string|null}  $data
     */
    public function takeOut(HarvestLot $lot, array $data): StockMovement
    {
        $type = MovementType::from($data['type']);
        if (! in_array($type, self::OUT_TYPES, true)) {
            throw ValidationException::withMessages(['type' => __('messages.lot_out_type')]);
        }
        $harvest = Harvest::query()->withoutGlobalScopes()->findOrFail($lot->harvest_id);
        if ($harvest->cancelled_at !== null) {
            throw ValidationException::withMessages(['lot' => __('messages.harvest_cancelled_already')]);
        }
        $item = InventoryItem::query()->withoutGlobalScopes()->findOrFail($lot->item_id);
        $warehouse = Warehouse::query()->withoutGlobalScopes()->findOrFail($lot->warehouse_id);
        $wanted = $this->ledger->toBase($item, (string) $data['quantity'], $data['unit'], $harvest->farm_id);
        if ($wanted->isGreaterThan($this->remaining($lot))) {
            throw ValidationException::withMessages(['quantity' => __('messages.lot_not_enough', [
                'left' => rtrim(rtrim((string) $this->remaining($lot)->toScale(2, RoundingMode::Down), '0'), '.'),
            ])]);
        }

        return $this->ledger->record($warehouse, $item, $type, [
            'quantity' => $data['quantity'],
            'unit' => $data['unit'],
            'occurred_at' => $data['occurred_at'] ?? now(),
            'farm_id' => $harvest->farm_id,
            'counterparty' => $data['counterparty'] ?? null,
            'total_price' => $type === MovementType::Sale ? ($data['total_price'] ?? null) : null,
            'reference' => $data['reference'] ?? $lot->code,
            'notes' => $data['notes'] ?? null,
            'harvest_lot_id' => $lot->id,
        ]);
    }

    /**
     * Sets a lot to the quantity actually weighed. The difference goes in or out of
     * stock as a count adjustment that keeps the lot's code.
     */
    public function correct(HarvestLot $lot, string|int|float $quantity, string $unit, ?string $reason, User $by): HarvestLot
    {
        $harvest = Harvest::query()->withoutGlobalScopes()->findOrFail($lot->harvest_id);
        if ($harvest->cancelled_at !== null) {
            throw ValidationException::withMessages(['lot' => __('messages.harvest_cancelled_already')]);
        }
        $item = InventoryItem::query()->withoutGlobalScopes()->findOrFail($lot->item_id);
        $warehouse = Warehouse::query()->withoutGlobalScopes()->findOrFail($lot->warehouse_id);
        $new = $this->ledger->toBase($item, (string) $quantity, $unit, $harvest->farm_id);
        $old = BigDecimal::of((string) $lot->quantity_base);
        $diff = $new->minus($old);
        if ($diff->isZero()) {
            return $lot;
        }
        if ($diff->isNegative() && $diff->abs()->isGreaterThan($this->remaining($lot))) {
            throw ValidationException::withMessages(['quantity' => __('messages.lot_correction_below_sold')]);
        }

        return DB::transaction(function () use ($lot, $item, $warehouse, $harvest, $quantity, $unit, $new, $diff, $reason): HarvestLot {
            $this->ledger->record($warehouse, $item, $diff->isPositive() ? MovementType::AdjustmentIn : MovementType::AdjustmentOut, [
                'quantity' => (string) $diff->abs(),
                'unit' => $this->baseUnit($item),
                'farm_id' => $harvest->farm_id,
                'reference' => $lot->code,
                'notes' => trim(__('messages.lot_corrected_note').' '.($reason ?? '')),
                'harvest_lot_id' => $lot->id,
            ]);
            $lot->update(['quantity' => (string) $quantity, 'unit' => $unit, 'quantity_base' => (string) $new]);

            return $lot;
        });
    }

    /**
     * Cancels a harvest logged by mistake. Whatever of its lots is still in stock is
     * taken back out; a lot already sold or used cannot be undone this way.
     */
    public function cancel(Harvest $harvest, string $reason, User $by): Harvest
    {
        if ($harvest->cancelled_at !== null) {
            throw ValidationException::withMessages(['harvest' => __('messages.harvest_cancelled_already')]);
        }
        $lots = HarvestLot::query()->withoutGlobalScopes()->where('harvest_id', $harvest->id)->get();
        foreach ($lots as $lot) {
            if (! $this->remaining($lot)->isEqualTo(BigDecimal::of((string) $lot->quantity_base))) {
                throw ValidationException::withMessages(['harvest' => __('messages.harvest_cancel_lot_used', ['lot' => $lot->code])]);
            }
        }

        return DB::transaction(function () use ($harvest, $lots, $reason, $by): Harvest {
            foreach ($lots as $lot) {
                $item = InventoryItem::query()->withoutGlobalScopes()->findOrFail($lot->item_id);
                $warehouse = Warehouse::query()->withoutGlobalScopes()->findOrFail($lot->warehouse_id);
                $this->ledger->record($warehouse, $item, MovementType::AdjustmentOut, [
                    'quantity' => (string) $lot->quantity_base,
                    'unit' => $this->baseUnit($item),
                    'farm_id' => $harvest->farm_id,
                    'reference' => $lot->code,
                    'notes' => trim(__('messages.harvest_cancelled_note').' '.$reason),
                    'harvest_lot_id' => $lot->id,
                ]);
            }
            $harvest->update(['cancelled_at' => now(), 'cancelled_by' => $by->id, 'cancel_reason' => mb_substr($reason, 0, 2000)]);
            app(PlantStems::class)->harvestCancelled($harvest);

            return $harvest;
        });
    }

    /**
     * Everything a lot code leads to: the harvest, its area and plants, and every
     * stock movement that carries the lot.
     *
     * @return array<string, mixed>
     */
    public function trace(HarvestLot $lot): array
    {
        $harvest = Harvest::query()->withoutGlobalScopes()->with('landUnit')->findOrFail($lot->harvest_id);
        $plants = DB::table('harvest_plants as hp')->join('plants as p', 'p.id', '=', 'hp.plant_id')
            ->where('hp.harvest_id', $harvest->id)->orderBy('p.tag_code')->limit(500)->get(['p.id', 'p.tag_code', 'p.row_no', 'p.position_no']);
        $movements = StockMovement::query()->withoutGlobalScopes()->where('harvest_lot_id', $lot->id)
            ->orderBy('occurred_at')->orderBy('created_at')->get();

        return ['harvest' => $harvest, 'plants' => $plants, 'movements' => $movements, 'remaining' => $this->remaining($lot)];
    }

    private function baseUnit(InventoryItem $item): string
    {
        return match ($item->dimension->value) {
            'mass' => 'kg', 'volume' => 'l', default => 'pcs',
        };
    }

    /** Farm a lot belongs to, for authorization. */
    public function farmOf(HarvestLot $lot): Farm
    {
        $farmId = Harvest::query()->withoutGlobalScopes()->whereKey($lot->harvest_id)->value('farm_id');

        return Farm::query()->withoutGlobalScopes()->findOrFail($farmId);
    }
}

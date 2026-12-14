<?php

namespace App\Domains\Inventory\Models;

use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Support\Concerns\HasSyncVersion;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Stock of one item in one warehouse, with its weighted average cost. Written only
 * by the InventoryLedger, in the same transaction as the movement.
 *
 * @property string $id
 * @property string $warehouse_id
 * @property string $item_id
 * @property string $quantity_base
 * @property string|null $average_cost
 * @property-read Warehouse $warehouse
 * @property-read InventoryItem $item
 */
class InventoryBalance extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids;

    protected $fillable = ['organization_id', 'warehouse_id', 'item_id', 'quantity_base', 'average_cost'];

    protected function casts(): array
    {
        return ['quantity_base' => 'decimal:6', 'average_cost' => 'decimal:6'];
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class)->withTrashed();
    }

    /** @return BelongsTo<InventoryItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'item_id')->withTrashed();
    }

    public function value(): ?float
    {
        return $this->average_cost === null ? null : round((float) $this->quantity_base * (float) $this->average_cost, 2);
    }
}

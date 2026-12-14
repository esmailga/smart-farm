<?php

namespace App\Domains\Equipment\Models;

use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\StockMovement;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A spare part, oil or fuel taken from stock for one maintenance job.
 *
 * @property string $id
 * @property string $maintenance_log_id
 * @property string $item_id
 * @property string $warehouse_id
 * @property string $stock_movement_id
 * @property string $quantity
 * @property string $unit
 * @property string $cost
 */
class MaintenancePart extends Model
{
    use BelongsToOrganization, HasUuids;

    protected $fillable = ['organization_id', 'maintenance_log_id', 'item_id', 'warehouse_id', 'stock_movement_id', 'quantity', 'unit', 'cost'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:6', 'cost' => 'decimal:2'];
    }

    /** @return BelongsTo<InventoryItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'item_id');
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return BelongsTo<StockMovement, $this> */
    public function movement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class, 'stock_movement_id');
    }
}

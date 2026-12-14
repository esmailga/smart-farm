<?php

namespace App\Domains\Inventory\Models;

use App\Domains\Equipment\Models\Equipment;
use App\Domains\Farms\Models\Season;
use App\Domains\Inventory\Enums\MovementType;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Models\User;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One line of the stock ledger. Never edited or deleted: mistakes are corrected
 * with an adjustment, so the history always adds up to the balance.
 *
 * @property string $id
 * @property string $warehouse_id
 * @property string $item_id
 * @property MovementType $type
 * @property string $quantity
 * @property string $unit
 * @property string $quantity_base
 * @property string|null $unit_cost
 * @property string|null $total_cost
 * @property string|null $unit_price
 * @property string|null $total_price
 * @property string $currency
 * @property string $balance_after
 * @property Carbon $occurred_at
 * @property string|null $transfer_id
 * @property string|null $harvest_lot_id
 */
class StockMovement extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity;

    protected $fillable = [
        'organization_id', 'warehouse_id', 'item_id', 'farm_id', 'season_id', 'type', 'quantity', 'unit',
        'quantity_base', 'unit_cost', 'total_cost', 'unit_price', 'total_price', 'currency', 'balance_after',
        'occurred_at', 'counterparty', 'reference', 'notes', 'transfer_id', 'harvest_lot_id', 'equipment_id', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'type' => MovementType::class,
            'quantity' => 'decimal:6',
            'quantity_base' => 'decimal:6',
            'unit_cost' => 'decimal:6',
            'total_cost' => 'decimal:2',
            'unit_price' => 'decimal:6',
            'total_price' => 'decimal:2',
            'balance_after' => 'decimal:6',
            'occurred_at' => 'datetime',
        ];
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

    /** @return BelongsTo<Equipment, $this> */
    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    /** @return BelongsTo<Season, $this> */
    public function season(): BelongsTo
    {
        return $this->belongsTo(Season::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

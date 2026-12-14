<?php

namespace App\Domains\Inventory\Models;

use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Part of a harvest with one grade, stored in one warehouse. The code is printed
 * on crates and sacks so a lot can be traced back to its plants.
 *
 * @property string $id
 * @property string $harvest_id
 * @property string|null $harvest_grade_id
 * @property string $code
 * @property string $quantity
 * @property string $unit
 * @property string $quantity_base
 * @property string $warehouse_id
 * @property string $item_id
 */
class HarvestLot extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity;

    protected $fillable = [
        'organization_id', 'harvest_id', 'harvest_grade_id', 'code', 'quantity', 'unit', 'quantity_base',
        'warehouse_id', 'item_id', 'stock_movement_id',
    ];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:6', 'quantity_base' => 'decimal:6'];
    }

    /** @return BelongsTo<Harvest, $this> */
    public function harvest(): BelongsTo
    {
        return $this->belongsTo(Harvest::class);
    }

    /** @return BelongsTo<HarvestGrade, $this> */
    public function grade(): BelongsTo
    {
        return $this->belongsTo(HarvestGrade::class, 'harvest_grade_id')->withTrashed();
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class)->withTrashed();
    }
}

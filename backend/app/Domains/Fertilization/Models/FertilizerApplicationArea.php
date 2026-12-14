<?php

namespace App\Domains\Fertilization\Models;

use App\Domains\Farms\Models\LandUnit;
use App\Domains\Inventory\Models\StockMovement;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The amount actually used in one section (or the whole farm) for an application.
 *
 * @property string $id
 * @property string $fertilizer_application_id
 * @property string|null $land_unit_id
 * @property string $quantity
 * @property string $unit
 * @property string|null $planned_quantity
 * @property string|null $planned_unit
 * @property string|null $stock_movement_id
 */
class FertilizerApplicationArea extends Model
{
    use HasUuids;

    protected $fillable = ['fertilizer_application_id', 'land_unit_id', 'quantity', 'unit', 'planned_quantity', 'planned_unit', 'stock_movement_id'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:6', 'planned_quantity' => 'decimal:6'];
    }

    /** @return BelongsTo<FertilizerApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(FertilizerApplication::class, 'fertilizer_application_id');
    }

    /** @return BelongsTo<LandUnit, $this> */
    public function landUnit(): BelongsTo
    {
        return $this->belongsTo(LandUnit::class)->withoutGlobalScopes()->withTrashed();
    }

    /** @return BelongsTo<StockMovement, $this> */
    public function movement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class, 'stock_movement_id')->withoutGlobalScopes();
    }
}

<?php

namespace App\Domains\Fertilization\Models;

use App\Domains\Farms\Models\LandUnit;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The fixed amount a plan line gives one section, or the whole farm when land_unit_id is null.
 *
 * @property string $id
 * @property string $fertilization_plan_line_id
 * @property string|null $land_unit_id
 * @property string $quantity
 * @property string $unit
 */
class FertilizationPlanAmount extends Model
{
    use HasUuids, LogsAllActivity;

    protected $fillable = ['fertilization_plan_line_id', 'land_unit_id', 'quantity', 'unit'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:6'];
    }

    protected static function booted(): void
    {
        $mark = fn (FertilizationPlanAmount $amount) => $amount->line()->first()?->plan()->first()?->markChanged();
        static::created($mark);
        static::updated(fn (FertilizationPlanAmount $amount) => array_diff(array_keys($amount->getChanges()), ['updated_at']) !== [] ? $mark($amount) : null);
        static::deleted($mark);
    }

    /** @return BelongsTo<FertilizationPlanLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(FertilizationPlanLine::class, 'fertilization_plan_line_id');
    }

    /** @return BelongsTo<LandUnit, $this> */
    public function landUnit(): BelongsTo
    {
        return $this->belongsTo(LandUnit::class)->withoutGlobalScopes()->withTrashed();
    }
}

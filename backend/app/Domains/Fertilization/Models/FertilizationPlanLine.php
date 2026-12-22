<?php

namespace App\Domains\Fertilization\Models;

use App\Domains\Catalogue\Models\GrowthStage;
use App\Domains\Fertilization\Enums\ApplicationMethod;
use App\Domains\Inventory\Models\InventoryItem;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One application in a plan: a fertilizer, how it is applied, and when (a crop calendar
 * stage and/or a free text timing), with a fixed amount for each section.
 *
 * @property string $id
 * @property string $fertilization_plan_id
 * @property string|null $blueprint_line_id the blueprint line this one was copied from
 * @property string|null $growth_stage_id
 * @property string $item_id
 * @property ApplicationMethod $method
 * @property string|null $timing
 * @property string|null $notes
 * @property int $sort
 */
class FertilizationPlanLine extends Model
{
    use HasUuids, LogsAllActivity;

    protected $fillable = ['fertilization_plan_id', 'blueprint_line_id', 'growth_stage_id', 'item_id', 'method', 'timing', 'notes', 'sort'];

    protected function casts(): array
    {
        return ['method' => ApplicationMethod::class, 'sort' => 'integer'];
    }

    protected static function booted(): void
    {
        $mark = fn (FertilizationPlanLine $line) => $line->plan()->first()?->markChanged();
        static::created($mark);
        static::updated(fn (FertilizationPlanLine $line) => array_diff(array_keys($line->getChanges()), ['updated_at', 'sort']) !== [] ? $mark($line) : null);
        static::deleted($mark);
    }

    /** @return BelongsTo<FertilizationPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(FertilizationPlan::class, 'fertilization_plan_id');
    }

    /** @return BelongsTo<GrowthStage, $this> */
    public function stage(): BelongsTo
    {
        return $this->belongsTo(GrowthStage::class, 'growth_stage_id');
    }

    /** @return BelongsTo<InventoryItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class)->withoutGlobalScopes();
    }

    /** @return HasMany<FertilizationPlanAmount, $this> */
    public function amounts(): HasMany
    {
        return $this->hasMany(FertilizationPlanAmount::class);
    }
}

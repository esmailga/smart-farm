<?php

namespace App\Domains\Inventory\Models;

use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\CropVariety;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Harvest\Enums\FlushTrigger;
use App\Domains\Harvest\Models\HarvestPlan;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Models\User;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Crop picked from some plants or an area on one day. Each lot (one per grade)
 * goes into a warehouse as a harvest stock movement.
 *
 * @property string $id
 * @property string $farm_id
 * @property string|null $land_unit_id
 * @property string $crop_id
 * @property string|null $crop_variety_id
 * @property Carbon $harvested_on
 * @property int $plant_count
 * @property string|null $harvest_plan_id
 * @property int|null $cut_number
 * @property FlushTrigger|null $flush_trigger
 * @property Carbon|null $cancelled_at
 * @property string|null $cancel_reason
 */
class Harvest extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = [
        'organization_id', 'farm_id', 'land_unit_id', 'season_id', 'crop_id', 'crop_variety_id', 'harvested_on',
        'plant_count', 'notes', 'created_by', 'phi_override_reason', 'phi_override_by', 'harvest_plan_id', 'cut_number',
        'flush_trigger', 'cancelled_at', 'cancelled_by', 'cancel_reason',
    ];

    protected function casts(): array
    {
        return [
            'harvested_on' => 'date', 'plant_count' => 'integer', 'cut_number' => 'integer',
            'flush_trigger' => FlushTrigger::class, 'cancelled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    /** @return BelongsTo<LandUnit, $this> */
    public function landUnit(): BelongsTo
    {
        return $this->belongsTo(LandUnit::class)->withTrashed();
    }

    /** @return BelongsTo<Crop, $this> */
    public function crop(): BelongsTo
    {
        return $this->belongsTo(Crop::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<CropVariety, $this> */
    public function variety(): BelongsTo
    {
        return $this->belongsTo(CropVariety::class, 'crop_variety_id')->withoutGlobalScopes();
    }

    /** @return HasMany<HarvestLot, $this> */
    public function lots(): HasMany
    {
        return $this->hasMany(HarvestLot::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsToMany<Plant, $this> */
    public function plants(): BelongsToMany
    {
        return $this->belongsToMany(Plant::class, 'harvest_plants');
    }

    /** @return BelongsTo<HarvestPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(HarvestPlan::class, 'harvest_plan_id')->withTrashed();
    }

    /** Harvests that still count: not cancelled. */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('cancelled_at');
    }
}

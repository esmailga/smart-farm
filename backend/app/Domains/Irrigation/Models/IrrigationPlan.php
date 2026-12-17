<?php

namespace App\Domains\Irrigation\Models;

use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\CropVariety;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Season;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * How one crop is watered on a farm, optionally only for one variety, one area (and the
 * areas inside it) or one season. The most specific active plan applies: area and variety,
 * then area and crop, then variety, then crop.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $farm_id
 * @property string $crop_id
 * @property string|null $crop_variety_id
 * @property string|null $land_unit_id
 * @property string|null $season_id
 * @property string $name
 * @property bool $is_active
 * @property bool $auto_tasks
 * @property string|null $notes
 * @property string|null $created_by
 */
class IrrigationPlan extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = [
        'organization_id', 'farm_id', 'crop_id', 'crop_variety_id', 'land_unit_id', 'season_id', 'name', 'is_active', 'auto_tasks', 'notes', 'created_by',
    ];

    protected $attributes = ['is_active' => true, 'auto_tasks' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'auto_tasks' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::creating(function (IrrigationPlan $plan): void {
            $plan->created_by ??= auth()->id();
        });
    }

    /** @return HasMany<IrrigationPlanLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(IrrigationPlanLine::class)->orderBy('sort');
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class)->withoutGlobalScopes();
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

    /** @return BelongsTo<LandUnit, $this> */
    public function landUnit(): BelongsTo
    {
        return $this->belongsTo(LandUnit::class)->withoutGlobalScopes()->withTrashed();
    }

    /** @return BelongsTo<Season, $this> */
    public function season(): BelongsTo
    {
        return $this->belongsTo(Season::class)->withoutGlobalScopes();
    }
}

<?php

namespace App\Domains\Irrigation\Models;

use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Irrigation\Enums\IrrigationMethod;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Models\User;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * One watering recorded by a worker: an area (or the whole farm) or some trees, on a day,
 * how it was watered, for how long or how much, and from which source.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $farm_id
 * @property string|null $land_unit_id
 * @property string|null $irrigation_plan_id
 * @property string|null $irrigation_plan_line_id
 * @property string|null $irrigation_asset_id
 * @property Carbon $watered_on
 * @property IrrigationMethod $method
 * @property string|null $hours
 * @property string|null $litres
 * @property int $plant_count
 * @property string|null $notes
 * @property string|null $created_by
 */
class Watering extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = [
        'organization_id', 'farm_id', 'land_unit_id', 'irrigation_plan_id', 'irrigation_plan_line_id', 'irrigation_asset_id',
        'watered_on', 'method', 'hours', 'litres', 'plant_count', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return ['watered_on' => 'date', 'method' => IrrigationMethod::class, 'plant_count' => 'integer'];
    }

    protected static function booted(): void
    {
        static::creating(function (Watering $watering): void {
            $watering->created_by ??= auth()->id();
        });
    }

    /** @return BelongsToMany<Plant, $this> */
    public function plants(): BelongsToMany
    {
        return $this->belongsToMany(Plant::class, 'watering_plants');
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<LandUnit, $this> */
    public function landUnit(): BelongsTo
    {
        return $this->belongsTo(LandUnit::class)->withoutGlobalScopes()->withTrashed();
    }

    /** @return BelongsTo<IrrigationPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(IrrigationPlan::class, 'irrigation_plan_id')->withoutGlobalScopes();
    }

    /** @return BelongsTo<IrrigationPlanLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(IrrigationPlanLine::class, 'irrigation_plan_line_id');
    }

    /** @return BelongsTo<IrrigationAsset, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(IrrigationAsset::class, 'irrigation_asset_id')->withoutGlobalScopes()->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

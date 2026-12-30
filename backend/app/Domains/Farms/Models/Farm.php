<?php

namespace App\Domains\Farms\Models;

use App\Domains\Billing\Models\Subscription;
use App\Domains\Irrigation\Models\IrrigationAsset;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Models\User;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use App\Support\LocalDay;
use Carbon\CarbonImmutable;
use Clickbar\Magellan\Data\Geometries\MultiPolygon;
use Clickbar\Magellan\Data\Geometries\Point;
use Database\Factories\FarmFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string|null $code
 * @property string $timezone
 * @property Point|null $location
 * @property MultiPolygon|null $boundary
 * @property string|null $area_m2
 * @property bool $is_active
 * @property bool $map_locked
 * @property int|null $map_zoom
 * @property Carbon|null $imagery_checked_at
 * @property Carbon|null $trial_used_at
 */
class Farm extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<FarmFactory> */
    use HasFactory;

    use HasSyncVersion;
    use HasUuids;
    use LogsAllActivity;
    use SoftDeletes;

    protected $fillable = [
        'organization_id', 'name', 'code', 'description', 'timezone', 'governorate', 'district',
        'address', 'location', 'boundary', 'area_m2', 'elevation_m', 'map_locked', 'map_zoom',
        'is_active', 'workers_create_tasks', 'irrigation_tasks',
    ];

    /** Database defaults, so freshly created models have them without a reload. */
    protected $attributes = [
        'timezone' => 'Asia/Aden',
        'is_active' => true,
        'map_locked' => false,
    ];

    protected function casts(): array
    {
        return [
            'location' => Point::class,
            'boundary' => MultiPolygon::class,
            'area_m2' => 'decimal:2',
            'elevation_m' => 'decimal:2',
            'map_locked' => 'boolean',
            'map_zoom' => 'integer',
            'is_active' => 'boolean',
            'workers_create_tasks' => 'boolean',
            'irrigation_tasks' => 'boolean',
            'imagery_checked_at' => 'datetime',
            'trial_used_at' => 'datetime',
        ];
    }

    /** The date on the farm now. */
    public function today(): CarbonImmutable
    {
        return LocalDay::in($this->timezone);
    }

    /** @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('can_create_tasks')->withTimestamps();
    }

    /** @return HasMany<Season, $this> */
    public function seasons(): HasMany
    {
        return $this->hasMany(Season::class);
    }

    /** @return HasMany<LandUnit, $this> */
    public function landUnits(): HasMany
    {
        return $this->hasMany(LandUnit::class);
    }

    /** @return HasMany<IrrigationAsset, $this> */
    public function irrigationAssets(): HasMany
    {
        return $this->hasMany(IrrigationAsset::class);
    }

    /** @return HasMany<Plant, $this> */
    public function plants(): HasMany
    {
        return $this->hasMany(Plant::class);
    }

    /** @return HasMany<Subscription, $this> */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    protected static function newFactory(): FarmFactory
    {
        return FarmFactory::new();
    }
}

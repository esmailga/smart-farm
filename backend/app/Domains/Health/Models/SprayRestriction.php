<?php

namespace App\Domains\Health\Models;

use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Support\Concerns\HasSyncVersion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * Safety intervals after a spray on some plants, an area or the whole farm: no harvest
 * before harvest_allowed_on (PHI), nobody enters before entry_allowed_at (REI).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $farm_id
 * @property string|null $land_unit_id
 * @property string|null $prescription_application_id
 * @property string|null $fertilizer_application_id
 * @property string $products
 * @property Carbon $applied_at
 * @property Carbon|null $harvest_allowed_on
 * @property Carbon|null $entry_allowed_at
 */
class SprayRestriction extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids;

    protected $fillable = [
        'organization_id', 'farm_id', 'land_unit_id', 'prescription_application_id', 'fertilizer_application_id',
        'products', 'applied_at', 'harvest_allowed_on', 'entry_allowed_at',
    ];

    protected function casts(): array
    {
        return ['applied_at' => 'datetime', 'harvest_allowed_on' => 'date', 'entry_allowed_at' => 'datetime'];
    }

    /** Harvest still blocked on the given day. */
    public function scopeBlocksHarvestOn(Builder $query, Carbon|string $day): void
    {
        $query->whereNotNull('harvest_allowed_on')->where('harvest_allowed_on', '>', Carbon::parse($day)->toDateString());
    }

    /** Re-entry interval still running. */
    public function scopeNoEntryNow(Builder $query): void
    {
        $query->whereNotNull('entry_allowed_at')->where('entry_allowed_at', '>', now());
    }

    /** @return BelongsTo<LandUnit, $this> */
    public function landUnit(): BelongsTo
    {
        return $this->belongsTo(LandUnit::class);
    }

    /** @return BelongsToMany<Plant, $this> */
    public function plants(): BelongsToMany
    {
        return $this->belongsToMany(Plant::class, 'spray_restriction_plants');
    }
}

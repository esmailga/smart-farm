<?php

namespace App\Domains\Calendar\Models;

use App\Domains\Catalogue\Models\GrowthStage;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Models\User;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * A growth stage seen in the field, compared with the crop calendar when it was recorded.
 *
 * @property string $id
 * @property string $farm_id
 * @property string|null $land_unit_id
 * @property string $crop_id
 * @property string|null $crop_variety_id
 * @property string $growth_stage_id
 * @property Carbon $observed_on
 * @property int $plant_count
 * @property Carbon|null $expected_from
 * @property Carbon|null $expected_to
 * @property int|null $deviation_days
 * @property-read GrowthStage $stage
 */
class StageObservation extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity;

    protected $fillable = [
        'organization_id', 'farm_id', 'land_unit_id', 'crop_id', 'crop_variety_id', 'growth_stage_id', 'observed_on',
        'plant_count', 'crop_calendar_id', 'expected_from', 'expected_to', 'deviation_days', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'observed_on' => 'date',
            'expected_from' => 'date',
            'expected_to' => 'date',
            'deviation_days' => 'integer',
            'plant_count' => 'integer',
        ];
    }

    /** @return BelongsTo<GrowthStage, $this> */
    public function stage(): BelongsTo
    {
        return $this->belongsTo(GrowthStage::class, 'growth_stage_id');
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    /** @return BelongsTo<LandUnit, $this> */
    public function landUnit(): BelongsTo
    {
        return $this->belongsTo(LandUnit::class);
    }

    /** @return BelongsToMany<Plant, $this> */
    public function plants(): BelongsToMany
    {
        return $this->belongsToMany(Plant::class, 'stage_observation_plants');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

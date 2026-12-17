<?php

namespace App\Domains\Harvest\Models;

use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Harvest\Enums\CountMethod;
use App\Domains\Harvest\Enums\FruitStage;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Models\User;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Fruit (or flowers) counted at one stage: on a single plant, or on a few sample
 * plants of an area and scaled up to every plant of that crop in the area.
 *
 * @property string $id
 * @property string $farm_id
 * @property string|null $plant_id
 * @property string|null $land_unit_id
 * @property string|null $crop_id
 * @property string|null $crop_variety_id
 * @property FruitStage $stage
 * @property CountMethod $method
 * @property Carbon $counted_on
 * @property int $count
 * @property int|null $sample_size
 * @property int|null $plants_total
 * @property int $estimated_total
 */
class FruitCount extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = [
        'organization_id', 'farm_id', 'plant_id', 'plant_stem_id', 'land_unit_id', 'season_id', 'crop_id', 'crop_variety_id', 'stage', 'method',
        'counted_on', 'count', 'sample_size', 'plants_total', 'estimated_total', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'stage' => FruitStage::class, 'method' => CountMethod::class, 'counted_on' => 'date',
            'count' => 'integer', 'sample_size' => 'integer', 'plants_total' => 'integer', 'estimated_total' => 'integer',
        ];
    }

    /** @return BelongsTo<Plant, $this> */
    public function plant(): BelongsTo
    {
        return $this->belongsTo(Plant::class)->withTrashed();
    }

    /** @return BelongsTo<LandUnit, $this> */
    public function landUnit(): BelongsTo
    {
        return $this->belongsTo(LandUnit::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Average per counted plant. */
    public function perPlant(): float
    {
        $plants = $this->plant_id ? 1 : max(1, (int) $this->sample_size);

        return $this->count / $plants;
    }
}

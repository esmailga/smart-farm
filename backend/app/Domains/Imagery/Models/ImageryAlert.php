<?php

namespace App\Domains\Imagery\Models;

use App\Domains\Farms\Models\LandUnit;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Support\Concerns\HasSyncVersion;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An area's vegetation index fell clearly below its recent average in a new scene.
 *
 * @property string $id
 * @property string $farm_id
 * @property string $land_unit_id
 * @property string $imagery_scene_id
 * @property Carbon $acquired_on
 * @property string $index
 * @property float $value
 * @property float $baseline
 * @property float $drop_pct
 * @property Carbon|null $notified_at
 */
class ImageryAlert extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids;

    protected $fillable = [
        'organization_id', 'farm_id', 'land_unit_id', 'imagery_scene_id', 'acquired_on', 'index', 'value', 'baseline', 'drop_pct', 'notified_at',
    ];

    protected function casts(): array
    {
        return [
            'acquired_on' => 'date', 'value' => 'float', 'baseline' => 'float', 'drop_pct' => 'float', 'notified_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<LandUnit, $this> */
    public function landUnit(): BelongsTo
    {
        return $this->belongsTo(LandUnit::class);
    }
}

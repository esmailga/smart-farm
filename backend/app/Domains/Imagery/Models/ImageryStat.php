<?php

namespace App\Domains\Imagery\Models;

use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Support\Concerns\HasSyncVersion;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One index of one area in one clear scene: the mean and spread over the clear
 * 10 m pixels inside the area.
 *
 * @property string $id
 * @property string $farm_id
 * @property string $land_unit_id
 * @property string $imagery_scene_id
 * @property Carbon $acquired_on
 * @property string $index
 * @property float $mean
 * @property float|null $min
 * @property float|null $max
 * @property float|null $p10
 * @property float|null $p90
 * @property float|null $std
 * @property int $pixels
 * @property float|null $cloud_pct
 */
class ImageryStat extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids;

    protected $fillable = [
        'organization_id', 'farm_id', 'land_unit_id', 'imagery_scene_id', 'acquired_on', 'index',
        'mean', 'min', 'max', 'p10', 'p90', 'std', 'pixels', 'cloud_pct',
    ];

    protected function casts(): array
    {
        return [
            'acquired_on' => 'date', 'mean' => 'float', 'min' => 'float', 'max' => 'float', 'p10' => 'float',
            'p90' => 'float', 'std' => 'float', 'pixels' => 'integer', 'cloud_pct' => 'float',
        ];
    }
}

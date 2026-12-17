<?php

namespace App\Domains\Imagery\Models;

use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A coloured PNG of one index over the farm for one scene, with the four corners
 * (longitude, latitude) it covers on the map.
 *
 * @property string $id
 * @property string $farm_id
 * @property string $imagery_scene_id
 * @property string $index
 * @property string $path
 * @property list<array{0: float, 1: float}> $coordinates
 */
class ImageryOverlay extends Model
{
    use BelongsToOrganization, HasUuids;

    protected $fillable = ['organization_id', 'farm_id', 'imagery_scene_id', 'index', 'path', 'coordinates'];

    protected function casts(): array
    {
        return ['coordinates' => 'array'];
    }
}

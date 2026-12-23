<?php

namespace App\Domains\Imagery\Models;

use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Support\Concerns\HasSyncVersion;
use Clickbar\Magellan\Data\Geometries\Polygon;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A patch inside an area whose index is well below the rest of that area in one scene.
 *
 * @property string $id
 * @property string $farm_id
 * @property string $land_unit_id
 * @property string $imagery_scene_id
 * @property string $index
 * @property Polygon $geometry
 * @property int $area_m2
 * @property float $value
 * @property float $usual
 */
class ImageryWeakSpot extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids;

    protected $fillable = ['organization_id', 'farm_id', 'land_unit_id', 'imagery_scene_id', 'index', 'geometry', 'area_m2', 'value', 'usual'];

    protected function casts(): array
    {
        return ['geometry' => Polygon::class, 'area_m2' => 'integer', 'value' => 'float', 'usual' => 'float'];
    }
}

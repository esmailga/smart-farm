<?php

namespace App\Domains\Irrigation\Models;

use App\Domains\Equipment\Models\Equipment;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Irrigation\Enums\AssetCondition;
use App\Domains\Irrigation\Enums\IrrigationAssetType;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Clickbar\Magellan\Data\Geometries\Geometry;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

/**
 * A well, pump, tank or valve (a point) or a pipe line (a line) on the farm map.
 * A pump can point to its machine in Equipment for hours and maintenance; a valve
 * lists the areas it waters.
 *
 * @property string $id
 * @property string $farm_id
 * @property IrrigationAssetType $type
 * @property string $name
 * @property string|null $code
 * @property Geometry|null $geometry
 * @property string|null $length_m
 * @property AssetCondition $condition
 * @property string|null $equipment_id
 * @property-read Equipment|null $equipment
 */
class IrrigationAsset extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = [
        'organization_id', 'farm_id', 'type', 'name', 'code', 'geometry', 'condition', 'depth_m', 'capacity_m3',
        'flow_rate_m3h', 'diameter_mm', 'equipment_id', 'notes',
    ];

    protected $attributes = ['condition' => 'working'];

    protected function casts(): array
    {
        return [
            'type' => IrrigationAssetType::class,
            'condition' => AssetCondition::class,
            'geometry' => Geometry::class,
            'length_m' => 'decimal:2',
            'depth_m' => 'decimal:2',
            'capacity_m3' => 'decimal:2',
            'flow_rate_m3h' => 'decimal:2',
            'diameter_mm' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saved(function (IrrigationAsset $asset): void {
            if ($asset->wasChanged('geometry') || $asset->wasRecentlyCreated) {
                $length = DB::selectOne('SELECT CASE WHEN ST_Dimension(geometry) = 1 THEN ST_Length(geometry::geography) END AS m FROM irrigation_assets WHERE id = ?', [$asset->id])?->m;
                $asset->forceFill(['length_m' => $length !== null ? round((float) $length, 2) : null])->saveQuietly();
            }
        });
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    /** @return BelongsTo<Equipment, $this> */
    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    /** Areas a valve waters. @return BelongsToMany<LandUnit, $this> */
    public function landUnits(): BelongsToMany
    {
        return $this->belongsToMany(LandUnit::class, 'irrigation_asset_land_unit');
    }
}

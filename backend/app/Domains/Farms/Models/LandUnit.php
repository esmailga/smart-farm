<?php

namespace App\Domains\Farms\Models;

use App\Domains\Farms\Enums\LandUnitType;
use App\Domains\Farms\Services\LandUnitHierarchy;
use App\Domains\Tasks\Services\AreaTasks;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Clickbar\Magellan\Data\Geometries\Geometry;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * An area (or line) on the farm map: field, block, row, greenhouse, bed, ...
 * Units nest freely through parent_id, always inside the same farm.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $farm_id
 * @property string|null $parent_id
 * @property LandUnitType $type
 * @property string $name
 * @property string|null $code
 * @property Geometry|null $geometry
 * @property string|null $area_m2
 * @property string|null $length_m
 * @property string|null $color
 * @property string|null $notes
 * @property array<string, mixed>|null $metadata
 * @property int $sort
 * @property string|null $crop_id the crop sown on the area, when its plants are not on the map one by one
 * @property string|null $crop_variety_id
 * @property Carbon|null $planted_on
 */
class LandUnit extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = [
        'organization_id', 'farm_id', 'parent_id', 'type', 'name', 'code', 'geometry',
        'color', 'notes', 'metadata', 'sort', 'crop_id', 'crop_variety_id', 'planted_on',
    ];

    protected $attributes = [
        'sort' => 0,
    ];

    protected function casts(): array
    {
        return [
            'type' => LandUnitType::class,
            'geometry' => Geometry::class,
            'area_m2' => 'decimal:2',
            'length_m' => 'decimal:2',
            'metadata' => 'array',
            'sort' => 'integer',
            'planted_on' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (LandUnit $unit): void {
            app(LandUnitHierarchy::class)->assertValidParent($unit);
        });

        // Area and length always come from the stored geometry (geodesic, in m² / m).
        static::saved(function (LandUnit $unit): void {
            if ($unit->wasChanged('geometry') || $unit->wasRecentlyCreated) {
                $unit->refreshMeasurements();
            }
        });

        // Children move up to the deleted unit's parent instead of being orphaned.
        static::deleting(function (LandUnit $unit): void {
            if ($unit->isForceDeleting()) {
                return;
            }

            LandUnit::query()->where('parent_id', $unit->getKey())->get()
                ->each(fn (LandUnit $child) => $child->update(['parent_id' => $unit->parent_id]));
            app(AreaTasks::class)->areaDeleted($unit);
            Plant::query()->where('land_unit_id', $unit->getKey())
                ->update(['land_unit_id' => $unit->parent_id]);
        });
    }

    public function refreshMeasurements(): void
    {
        $row = DB::selectOne(<<<'SQL'
            SELECT
                CASE WHEN ST_Dimension(geometry) = 2 THEN ST_Area(geometry::geography) END AS area_m2,
                CASE WHEN ST_Dimension(geometry) = 1 THEN ST_Length(geometry::geography) END AS length_m
            FROM land_units WHERE id = ?
            SQL, [$this->getKey()]);

        $this->forceFill([
            'area_m2' => $row?->area_m2 !== null ? round((float) $row->area_m2, 2) : null,
            'length_m' => $row?->length_m !== null ? round((float) $row->length_m, 2) : null,
        ]);

        static::query()->withoutGlobalScopes()->whereKey($this->getKey())
            ->update($this->only(['area_m2', 'length_m']));
        $this->syncOriginalAttributes(['area_m2', 'length_m']);
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    /** @return BelongsTo<LandUnit, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(LandUnit::class, 'parent_id');
    }

    /** @return HasMany<LandUnit, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(LandUnit::class, 'parent_id');
    }

    /** @return HasMany<Plant, $this> */
    public function plants(): HasMany
    {
        return $this->hasMany(Plant::class);
    }

    public function displayColor(): string
    {
        return $this->color ?: $this->type->defaultColor();
    }
}

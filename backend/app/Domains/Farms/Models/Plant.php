<?php

namespace App\Domains\Farms\Models;

use App\Domains\Farms\Enums\PlantStatus;
use App\Domains\Farms\Exceptions\InvalidLandUnitException;
use App\Domains\Farms\Services\TagCodeGenerator;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Clickbar\Magellan\Data\Geometries\Point;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * One tracked tree or plant, with a unique tag (QR / NFC) inside its organization.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $farm_id
 * @property string|null $land_unit_id
 * @property string|null $crop_id
 * @property string|null $crop_variety_id
 * @property string|null $rootstock_id
 * @property string $tag_code
 * @property Point|null $location
 * @property int|null $row_no
 * @property int|null $position_no
 * @property Carbon|null $planted_at
 * @property string|null $source
 * @property PlantStatus $status
 * @property int|null $health_score
 * @property string|null $height_cm
 * @property string|null $canopy_diameter_cm
 * @property string|null $trunk_circumference_cm
 * @property string|null $notes
 * @property array<string, mixed>|null $metadata
 * @property string|null $import_batch_id
 * @property-read Farm $farm
 * @property-read LandUnit|null $landUnit
 * @property-read Collection<int, PlantStem> $stems
 */
class Plant extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = [
        'organization_id', 'farm_id', 'land_unit_id', 'crop_id', 'crop_variety_id', 'rootstock_id', 'tag_code', 'location', 'row_no', 'position_no',
        'planted_at', 'source', 'status', 'health_score', 'height_cm', 'canopy_diameter_cm',
        'trunk_circumference_cm', 'notes', 'metadata', 'import_batch_id',
    ];

    protected $attributes = [
        'status' => 'healthy',
    ];

    protected function casts(): array
    {
        return [
            'location' => Point::class,
            'status' => PlantStatus::class,
            'planted_at' => 'date',
            'row_no' => 'integer',
            'position_no' => 'integer',
            'health_score' => 'integer',
            'height_cm' => 'decimal:2',
            'canopy_diameter_cm' => 'decimal:2',
            'trunk_circumference_cm' => 'decimal:2',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Plant $plant): void {
            if (blank($plant->tag_code)) {
                $plant->tag_code = app(TagCodeGenerator::class)->generate($plant->organization_id);
            }
        });

        static::saving(function (Plant $plant): void {
            $plant->tag_code = TagCodeGenerator::normalize($plant->tag_code);

            if ($plant->land_unit_id === null) {
                return;
            }

            $unitFarm = LandUnit::query()->withoutGlobalScopes()
                ->whereKey($plant->land_unit_id)->value('farm_id');

            if ($unitFarm !== $plant->farm_id) {
                throw InvalidLandUnitException::otherFarm();
            }
        });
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

    /**
     * Pseudostems of a mat (crops that grow in mats, such as banana), oldest first.
     *
     * @return HasMany<PlantStem, $this>
     */
    public function stems(): HasMany
    {
        return $this->hasMany(PlantStem::class)->orderBy('number');
    }

    /** Address encoded in the QR tag. Scanning it opens this plant's card. */
    public function tagUrl(): string
    {
        return route('tags.show', ['code' => $this->tag_code]);
    }
}

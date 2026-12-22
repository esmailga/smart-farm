<?php

namespace App\Domains\Inventory\Models;

use App\Domains\Analysis\Enums\Measurement;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\CropVariety;
use App\Domains\Health\Enums\ToxicityClass;
use App\Domains\Inventory\Enums\ItemType;
use App\Domains\Reference\Enums\Dimension;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Anything kept in stock. Quantities are stored in the base unit of the item's
 * dimension (kg, l or pcs); people enter them in any unit of that dimension.
 * Harvested crops are one item per crop, variety and grade.
 *
 * @property string $id
 * @property ItemType $type
 * @property string $name
 * @property string|null $code
 * @property Dimension $dimension
 * @property string $default_unit
 * @property string|null $reorder_level
 * @property string|null $crop_id
 * @property string|null $crop_variety_id
 * @property string|null $harvest_grade_id
 * @property bool $is_active
 * @property string|null $active_ingredient
 * @property string|null $registration_number
 * @property int|null $phi_days
 * @property int|null $rei_hours
 * @property ToxicityClass|null $toxicity_class
 */
class InventoryItem extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity, SoftDeletes;

    /** What a fertilizer can contain: the column with its percentage => the measurements of a test it answers. */
    public const NUTRIENTS = [
        'n_pct' => [Measurement::NitrateNitrogen, Measurement::Nitrogen],
        'p_pct' => [Measurement::Phosphorus],
        'k_pct' => [Measurement::Potassium],
        'ca_pct' => [Measurement::Calcium],
        'mg_pct' => [Measurement::Magnesium],
        's_pct' => [Measurement::Sulfur],
        'fe_pct' => [Measurement::Iron],
        'zn_pct' => [Measurement::Zinc],
        'mn_pct' => [Measurement::Manganese],
        'cu_pct' => [Measurement::Copper],
        'b_pct' => [Measurement::Boron],
    ];

    protected $fillable = [
        'organization_id', 'type', 'name', 'code', 'dimension', 'default_unit', 'manufacturer', 'active_ingredient',
        'n_pct', 'p_pct', 'k_pct', 'ca_pct', 'mg_pct', 's_pct', 'fe_pct', 'zn_pct', 'mn_pct', 'cu_pct', 'b_pct',
        'phi_days', 'rei_hours', 'registration_number', 'formulation', 'toxicity_class', 'reorder_level', 'crop_id', 'crop_variety_id',
        'harvest_grade_id', 'notes', 'is_active',
    ];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return [
            'type' => ItemType::class,
            'dimension' => Dimension::class,
            'n_pct' => 'decimal:2',
            'p_pct' => 'decimal:2',
            'k_pct' => 'decimal:2',
            'ca_pct' => 'decimal:3',
            'mg_pct' => 'decimal:3',
            's_pct' => 'decimal:3',
            'fe_pct' => 'decimal:3',
            'zn_pct' => 'decimal:3',
            'mn_pct' => 'decimal:3',
            'cu_pct' => 'decimal:3',
            'b_pct' => 'decimal:3',
            'phi_days' => 'integer',
            'rei_hours' => 'integer',
            'toxicity_class' => ToxicityClass::class,
            'reorder_level' => 'decimal:6',
            'is_active' => 'boolean',
        ];
    }

    public function baseUnit(): string
    {
        return $this->dimension->baseUnitCode();
    }

    /** @return list<string> the columns of NUTRIENTS this product has some of */
    public function nutrients(): array
    {
        return array_values(array_filter(array_keys(self::NUTRIENTS), fn (string $column) => (float) $this->getAttribute($column) > 0));
    }

    /** Whether it adds the nutrient a test measured. */
    public function contains(Measurement $measurement): bool
    {
        foreach (self::NUTRIENTS as $column => $measurements) {
            if (in_array($measurement, $measurements, true)) {
                return (float) $this->getAttribute($column) > 0;
            }
        }

        return false;
    }

    /** @return BelongsTo<Crop, $this> */
    public function crop(): BelongsTo
    {
        return $this->belongsTo(Crop::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<CropVariety, $this> */
    public function variety(): BelongsTo
    {
        return $this->belongsTo(CropVariety::class, 'crop_variety_id')->withoutGlobalScopes();
    }

    /** @return BelongsTo<HarvestGrade, $this> */
    public function grade(): BelongsTo
    {
        return $this->belongsTo(HarvestGrade::class, 'harvest_grade_id')->withTrashed();
    }

    /** @return HasMany<InventoryBalance, $this> */
    public function balances(): HasMany
    {
        return $this->hasMany(InventoryBalance::class, 'item_id');
    }
}

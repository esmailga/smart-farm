<?php

namespace App\Domains\Catalogue\Models;

use App\Domains\Catalogue\Concerns\SharedCatalogueItem;
use App\Domains\Catalogue\Enums\CropCategory;
use App\Domains\Catalogue\Enums\CropLifecycle;
use App\Domains\Catalogue\Enums\HarvestPart;
use App\Domains\Farms\Services\PlantStems;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\HasTranslatableInputs;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

/**
 * A crop species (mango, coffee, tomato...). Global crops are curated by the
 * platform; organizations add their own or customise a global one (see
 * SharedCatalogueItem). Varieties, rootstocks and growth stages hang off the
 * root crop.
 *
 * @property string $id
 * @property string $code
 * @property string $name
 * @property string|null $scientific_name
 * @property CropCategory $category
 * @property CropLifecycle $lifecycle
 * @property HarvestPart $harvest_part
 * @property int|null $max_stems stems kept per mat; null: the crop does not grow in mats
 * @property string|null $image_path
 * @property string|null $notes
 * @property int $sort
 */
class Crop extends Model
{
    use HasSyncVersion, HasTranslatableInputs, HasUuids, LogsAllActivity, SharedCatalogueItem, SoftDeletes;

    /** @var list<string> */
    public array $translatable = ['name', 'notes'];

    protected $fillable = [
        'organization_id', 'base_id', 'code', 'name', 'name_translations', 'notes', 'notes_translations',
        'scientific_name', 'category', 'lifecycle', 'harvest_part', 'max_stems', 'image_path', 'is_active', 'sort',
    ];

    protected $attributes = [
        'is_active' => true,
        'sort' => 0,
    ];

    protected static function booted(): void
    {
        // Plants already on the maps get their first stem when their crop starts to grow in mats.
        static::saved(function (Crop $crop): void {
            if ($crop->max_stems !== null && ($crop->wasRecentlyCreated || $crop->wasChanged('max_stems'))) {
                app(PlantStems::class)->seedForCrop($crop);
            }
        });
        // An organization going back to the platform's version of the crop.
        static::deleted(function (Crop $crop): void {
            if ($crop->isOverride()) {
                app(PlantStems::class)->seedForCrop($crop);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'category' => CropCategory::class,
            'lifecycle' => CropLifecycle::class,
            'harvest_part' => HarvestPart::class,
            'is_active' => 'boolean',
            'sort' => 'integer',
            'max_stems' => 'integer',
        ];
    }

    /** @return HasMany<CropVariety, $this> */
    public function varieties(): HasMany
    {
        return $this->hasMany(CropVariety::class);
    }

    /** @return HasMany<Rootstock, $this> */
    public function rootstocks(): HasMany
    {
        return $this->hasMany(Rootstock::class);
    }

    /** @return HasMany<GrowthStage, $this> */
    public function growthStages(): HasMany
    {
        return $this->hasMany(GrowthStage::class)->orderBy('sort');
    }

    /** Uploaded picture, else the built-in artwork for the code, else the seedling. */
    public function displayImageUrl(): string
    {
        return $this->imageUrl() ?? self::artworkUrl($this->code);
    }

    public static function artworkUrl(?string $code): string
    {
        $file = $code && preg_match('/^[a-z0-9_]+$/', $code) && is_file(public_path("images/crops/{$code}.svg"))
            ? "images/crops/{$code}.svg"
            : 'images/crops/default.svg';

        return asset($file);
    }

    /** An uploaded picture, else null (the web app then shows the built-in artwork for the code). */
    public function imageUrl(): ?string
    {
        return $this->image_path ? Storage::disk('public')->url($this->image_path) : null;
    }
}

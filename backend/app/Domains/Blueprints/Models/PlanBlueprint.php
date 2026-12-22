<?php

namespace App\Domains\Blueprints\Models;

use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\CropVariety;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\HasTranslatableInputs;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A fertilization or irrigation plan written by the platform for a crop (optionally one
 * variety). It belongs to no farm: clients start their own plan from it.
 *
 * @property string $id
 * @property BlueprintKind $kind
 * @property string $crop_id
 * @property string|null $crop_variety_id
 * @property string $name
 * @property string|null $notes
 * @property bool $is_active
 * @property-read Collection<int, PlanBlueprintLine> $lines
 */
class PlanBlueprint extends Model
{
    use HasSyncVersion, HasTranslatableInputs, HasUuids, LogsAllActivity, SoftDeletes;

    /** @var list<string> */
    public array $translatable = ['name', 'notes'];

    protected $fillable = ['kind', 'crop_id', 'crop_variety_id', 'name', 'name_translations', 'notes', 'notes_translations', 'is_active'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['kind' => BlueprintKind::class, 'is_active' => 'boolean'];
    }

    /** @return HasMany<PlanBlueprintLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(PlanBlueprintLine::class)->orderBy('sort');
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
}

<?php

namespace App\Domains\Catalogue\Models;

use App\Domains\Catalogue\Concerns\SharedCatalogueItem;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\HasTranslatableInputs;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A cultivar of a crop (e.g. Udaini coffee, Taimour mango).
 *
 * Belongs to the root (global or organization) crop. Global items are curated by the
 * platform; organizations add their own or customise a global one.
 *
 * @property string $id
 * @property string $crop_id
 * @property string|null $code
 * @property string $name
 * @property string|null $notes
 * @property int $sort
 * @property-read Crop $crop
 */
class CropVariety extends Model
{
    use HasSyncVersion, HasTranslatableInputs, HasUuids, LogsAllActivity, SharedCatalogueItem, SoftDeletes;

    /** @var list<string> */
    public array $translatable = ['name', 'notes'];

    protected $fillable = [
        'organization_id', 'base_id', 'crop_id', 'code', 'name', 'name_translations', 'notes', 'notes_translations',
        'origin', 'is_active', 'sort',
    ];

    protected $attributes = [
        'is_active' => true,
        'sort' => 0,
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort' => 'integer',
        ];
    }

    /** @return BelongsTo<Crop, $this> */
    public function crop(): BelongsTo
    {
        return $this->belongsTo(Crop::class)->withoutGlobalScopes();
    }
}

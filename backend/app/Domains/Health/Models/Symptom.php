<?php

namespace App\Domains\Health\Models;

use App\Domains\Catalogue\Concerns\SharedCatalogueItem;
use App\Domains\Health\Enums\AffectedPart;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\HasTranslatableInputs;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

/**
 * Something seen on a plant (yellow leaf edges, fruit drop, sticky honeydew...), with the
 * part of the plant where it shows. Global symptoms are curated by the platform;
 * organizations add their own or customise a global one (see SharedCatalogueItem).
 *
 * @property string $id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property AffectedPart $affected_part
 * @property string|null $image_path
 * @property bool $is_active
 * @property int $sort
 */
class Symptom extends Model
{
    use HasSyncVersion, HasTranslatableInputs, HasUuids, LogsAllActivity, SharedCatalogueItem, SoftDeletes;

    /** @var list<string> */
    public array $translatable = ['name', 'description'];

    protected $fillable = [
        'organization_id', 'base_id', 'code', 'name', 'name_translations', 'description', 'description_translations',
        'affected_part', 'image_path', 'is_active', 'sort',
    ];

    protected $attributes = [
        'is_active' => true,
        'sort' => 0,
    ];

    protected function casts(): array
    {
        return [
            'affected_part' => AffectedPart::class,
            'is_active' => 'boolean',
            'sort' => 'integer',
        ];
    }

    public function imageUrl(): ?string
    {
        return $this->image_path ? Storage::disk('public')->url($this->image_path) : null;
    }
}

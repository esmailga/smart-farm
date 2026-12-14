<?php

namespace App\Domains\Equipment\Models;

use App\Domains\Catalogue\Concerns\SharedCatalogueItem;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\HasTranslatableInputs;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A kind of equipment. The platform list (organization_id null) is offered to everyone;
 * each organization adds its own types next to it.
 *
 * @property string $id
 * @property string|null $organization_id
 * @property string|null $code
 * @property string $name
 * @property bool $tracks_hours
 * @property bool $is_active
 * @property int $sort
 */
class EquipmentType extends Model
{
    use HasSyncVersion, HasTranslatableInputs, HasUuids, LogsAllActivity, SharedCatalogueItem, SoftDeletes;

    /** @var list<string> */
    public array $translatable = ['name'];

    protected $fillable = ['organization_id', 'code', 'name', 'name_translations', 'tracks_hours', 'is_active', 'sort'];

    protected $attributes = ['is_active' => true, 'tracks_hours' => false, 'sort' => 0];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'tracks_hours' => 'boolean', 'sort' => 'integer'];
    }

    /** @return HasMany<Equipment, $this> */
    public function equipment(): HasMany
    {
        return $this->hasMany(Equipment::class);
    }
}

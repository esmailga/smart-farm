<?php

namespace App\Domains\Catalogue\Models;

use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\HasTranslatableInputs;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A BBCH principal growth stage of a crop (00 = germination / bud development,
 * ... 89 = fully ripe, 9x = senescence). Curated by the platform; organizations
 * write the stages of the crops they add themselves.
 *
 * @property string $id
 * @property string $crop_id
 * @property string $bbch_code
 * @property string $name
 * @property string|null $description
 * @property int $sort
 */
class GrowthStage extends Model
{
    use HasSyncVersion, HasTranslatableInputs, HasUuids, LogsAllActivity;

    /** @var list<string> */
    public array $translatable = ['name', 'description'];

    protected $fillable = ['crop_id', 'bbch_code', 'name', 'name_translations', 'description', 'description_translations', 'sort'];

    protected function casts(): array
    {
        return ['sort' => 'integer'];
    }

    /** @return BelongsTo<Crop, $this> */
    public function crop(): BelongsTo
    {
        return $this->belongsTo(Crop::class)->withoutGlobalScopes();
    }
}

<?php

namespace App\Domains\Weather\Models;

use App\Domains\Catalogue\Models\Crop;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A farm's own alert limits, base temperature and crop water factors for one crop.
 * Keys left out use the crop's defaults (see CropWeatherDefaults).
 *
 * @property string $id
 * @property string $farm_id
 * @property string|null $crop_id
 * @property array<string, float> $values
 */
class FarmWeatherSetting extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity;

    protected $fillable = ['organization_id', 'farm_id', 'crop_id', 'values'];

    protected function casts(): array
    {
        return ['values' => 'array'];
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    /** @return BelongsTo<Crop, $this> */
    public function crop(): BelongsTo
    {
        return $this->belongsTo(Crop::class);
    }
}

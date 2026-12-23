<?php

namespace App\Domains\Imagery\Models;

use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Support\Concerns\HasSyncVersion;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A Sentinel-2 scene processed for a farm. Scenes where every area was too cloudy
 * are kept too (usable = false), so they are not downloaded again.
 *
 * @property string $id
 * @property string $farm_id
 * @property string $scene_key
 * @property string|null $platform
 * @property Carbon $acquired_at
 * @property Carbon $acquired_on
 * @property float|null $scene_cloud_pct
 * @property bool $usable
 * @property bool $weak_spots_checked
 */
class ImageryScene extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids;

    protected $fillable = ['organization_id', 'farm_id', 'scene_key', 'platform', 'acquired_at', 'acquired_on', 'scene_cloud_pct', 'usable', 'weak_spots_checked'];

    protected function casts(): array
    {
        return ['acquired_at' => 'datetime', 'acquired_on' => 'date', 'scene_cloud_pct' => 'float', 'usable' => 'boolean', 'weak_spots_checked' => 'boolean'];
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    /** @return HasMany<ImageryOverlay, $this> */
    public function overlays(): HasMany
    {
        return $this->hasMany(ImageryOverlay::class);
    }
}

<?php

namespace App\Domains\Weather\Models;

use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Domains\Weather\Enums\WeatherAlertKind;
use App\Support\Concerns\HasSyncVersion;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A weather risk in the forecast for a farm (and the crop it threatens). One per
 * farm, kind, crop and local day, so a forecast that is downloaded again does not
 * repeat the notification.
 *
 * @property string $id
 * @property string $farm_id
 * @property string|null $crop_id
 * @property WeatherAlertKind $kind
 * @property Carbon $local_date
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property float $value
 * @property float $threshold
 * @property Carbon|null $notified_at
 */
class WeatherAlert extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids;

    protected $fillable = ['organization_id', 'farm_id', 'crop_id', 'kind', 'local_date', 'starts_at', 'ends_at', 'value', 'threshold', 'notified_at'];

    protected function casts(): array
    {
        return [
            'kind' => WeatherAlertKind::class, 'local_date' => 'date', 'starts_at' => 'datetime', 'ends_at' => 'datetime',
            'value' => 'float', 'threshold' => 'float', 'notified_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }
}

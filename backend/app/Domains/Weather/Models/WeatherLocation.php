<?php

namespace App\Domains\Weather\Models;

use App\Domains\Farms\Models\Farm;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A rounded coordinate that weather is downloaded for. Platform data: every farm
 * near it shares the same forecast and history.
 *
 * @property string $id
 * @property string $latitude
 * @property string $longitude
 * @property string|null $elevation_m
 * @property string $timezone
 * @property Carbon|null $forecast_fetched_at
 * @property Carbon|null $forecast_expires_at
 * @property string|null $forecast_last_modified
 * @property Carbon|null $history_through
 * @property Carbon|null $history_fetched_at
 */
class WeatherLocation extends Model
{
    use HasUuids;

    protected $fillable = [
        'latitude', 'longitude', 'elevation_m', 'timezone', 'forecast_fetched_at', 'forecast_expires_at', 'forecast_last_modified',
        'history_through', 'history_fetched_at',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:4', 'longitude' => 'decimal:4', 'elevation_m' => 'decimal:2',
            'forecast_fetched_at' => 'datetime', 'forecast_expires_at' => 'datetime',
            'history_through' => 'date', 'history_fetched_at' => 'datetime',
        ];
    }

    /** @return HasMany<Farm, $this> */
    public function farms(): HasMany
    {
        return $this->hasMany(Farm::class)->withoutGlobalScopes();
    }

    /** @return HasMany<WeatherHour, $this> */
    public function hours(): HasMany
    {
        return $this->hasMany(WeatherHour::class);
    }

    /** @return HasMany<WeatherDay, $this> */
    public function days(): HasMany
    {
        return $this->hasMany(WeatherDay::class);
    }
}

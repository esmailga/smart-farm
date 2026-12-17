<?php

namespace App\Domains\Weather\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One day at a weather location: measured (NASA POWER) or worked out from the forecast.
 *
 * @property string $weather_location_id
 * @property Carbon $date
 * @property string $source
 * @property float|null $tmin_c
 * @property float|null $tmax_c
 * @property float|null $tmean_c
 * @property float|null $humidity
 * @property float|null $precip_mm
 * @property float|null $wind_ms
 * @property float|null $solar_mj
 * @property float|null $et0_mm
 * @property string|null $symbol
 */
class WeatherDay extends Model
{
    public const SOURCE_POWER = 'power';

    public const SOURCE_FORECAST = 'forecast';

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'date' => 'date', 'tmin_c' => 'float', 'tmax_c' => 'float', 'tmean_c' => 'float', 'humidity' => 'float',
            'precip_mm' => 'float', 'wind_ms' => 'float', 'solar_mj' => 'float', 'et0_mm' => 'float',
        ];
    }
}

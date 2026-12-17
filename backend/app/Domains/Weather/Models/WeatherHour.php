<?php

namespace App\Domains\Weather\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One forecast hour at a weather location (UTC).
 *
 * @property string $weather_location_id
 * @property Carbon $time
 * @property string|null $temp_c
 * @property string|null $humidity
 * @property string|null $dew_point_c
 * @property string|null $wind_ms
 * @property string|null $gust_ms
 * @property int|null $wind_dir
 * @property string|null $cloud_pct
 * @property float|null $precip_mm
 * @property int $period_hours
 * @property string|null $symbol
 */
class WeatherHour extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'time' => 'datetime', 'temp_c' => 'float', 'humidity' => 'float', 'dew_point_c' => 'float', 'wind_ms' => 'float',
            'gust_ms' => 'float', 'wind_dir' => 'integer', 'cloud_pct' => 'float', 'precip_mm' => 'float', 'period_hours' => 'integer',
        ];
    }
}

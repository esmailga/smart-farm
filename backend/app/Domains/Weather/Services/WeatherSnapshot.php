<?php

namespace App\Domains\Weather\Services;

use App\Domains\Farms\Models\Farm;
use App\Domains\Weather\Models\WeatherDay;
use App\Domains\Weather\Models\WeatherHour;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The weather at the time of a field record (fertilizer or treatment), saved with it
 * so later reports know the conditions: the forecast hour nearest to the time, or
 * the day's values when no hour is close enough.
 */
class WeatherSnapshot
{
    /** @return array<string, mixed>|null */
    public function at(Farm $farm, CarbonInterface $time, bool $wholeDay = false): ?array
    {
        if (! $farm->weather_location_id) {
            return null;
        }
        $time = CarbonImmutable::instance($time);

        if (! $wholeDay) {
            $hour = WeatherHour::query()->where('weather_location_id', $farm->weather_location_id)->where('period_hours', 1)
                ->whereBetween('time', [$time->subHours(3)->utc(), $time->addHours(3)->utc()])
                ->orderByRaw('ABS(EXTRACT(EPOCH FROM (time - ?::timestamp)))', [$time->utc()->toDateTimeString()])->first();
            if ($hour) {
                return [
                    'source' => 'forecast_hour',
                    'time' => $hour->time->toIso8601String(),
                    'temp_c' => $hour->temp_c, 'humidity' => $hour->humidity, 'wind_ms' => $hour->wind_ms,
                    'gust_ms' => $hour->gust_ms, 'precip_mm' => $hour->precip_mm, 'symbol' => $hour->symbol,
                ];
            }
        }

        $date = $time->setTimezone($farm->timezone ?: 'Asia/Aden')->toDateString();
        $day = WeatherDay::query()->where('weather_location_id', $farm->weather_location_id)->where('date', $date)->first();

        return $day ? [
            'source' => $day->source === WeatherDay::SOURCE_POWER ? 'measured_day' : 'forecast_day',
            'date' => $date,
            'tmin_c' => $day->tmin_c, 'tmax_c' => $day->tmax_c, 'humidity' => $day->humidity,
            'wind_ms' => $day->wind_ms, 'precip_mm' => $day->precip_mm, 'et0_mm' => $day->et0_mm,
        ] : null;
    }
}

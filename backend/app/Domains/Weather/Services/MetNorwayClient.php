<?php

namespace App\Domains\Weather\Services;

use App\Domains\Weather\Contracts\ForecastProvider;
use App\Domains\Weather\Support\Forecast;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

/**
 * MET Norway Locationforecast 2.0 ("complete", for dew point and gusts). Free, also for
 * commercial use, CC BY 4.0. The terms ask for an identifying User-Agent, at most 4
 * decimals in coordinates, and respecting Expires / If-Modified-Since.
 */
class MetNorwayClient implements ForecastProvider
{
    public function forecast(float $latitude, float $longitude, ?float $elevation, ?string $lastModified): ?Forecast
    {
        $query = ['lat' => round($latitude, 4), 'lon' => round($longitude, 4)];
        if ($elevation !== null) {
            $query['altitude'] = (int) round($elevation);
        }
        $headers = ['User-Agent' => self::userAgent()];
        if ($lastModified) {
            $headers['If-Modified-Since'] = $lastModified;
        }

        $response = Http::withHeaders($headers)->timeout(30)->retry(2, 2000, throw: false)
            ->get(config('weather.met_norway.url'), $query);

        $expires = $response->header('Expires') ? CarbonImmutable::parse($response->header('Expires')) : null;
        if ($response->status() === 304) {
            return new Forecast([], $expires, $lastModified, null);
        }
        $response->throw();

        $json = $response->json();
        $hours = [];
        foreach ($json['properties']['timeseries'] ?? [] as $step) {
            $now = $step['data']['instant']['details'] ?? [];
            $next = $step['data']['next_1_hours'] ?? null;
            $period = 1;
            if ($next === null && isset($step['data']['next_6_hours'])) {
                $next = $step['data']['next_6_hours'];
                $period = 6;
            }
            $hours[] = [
                'time' => CarbonImmutable::parse($step['time'])->utc(),
                'temp_c' => self::number($now['air_temperature'] ?? null),
                'humidity' => self::number($now['relative_humidity'] ?? null),
                'dew_point_c' => self::number($now['dew_point_temperature'] ?? null),
                'wind_ms' => self::number($now['wind_speed'] ?? null),
                'gust_ms' => self::number($now['wind_speed_of_gust'] ?? null),
                'wind_dir' => isset($now['wind_from_direction']) ? (int) round((float) $now['wind_from_direction']) % 360 : null,
                'cloud_pct' => self::number($now['cloud_area_fraction'] ?? null),
                'precip_mm' => self::number($next['details']['precipitation_amount'] ?? null),
                'period_hours' => $period,
                'symbol' => $next['summary']['symbol_code'] ?? null,
            ];
        }
        $altitude = $json['geometry']['coordinates'][2] ?? null;

        return new Forecast($hours, $expires, $response->header('Last-Modified') ?: null, is_numeric($altitude) ? (float) $altitude : null);
    }

    public static function userAgent(): string
    {
        $contact = trim((string) config('weather.contact')) ?: (string) config('app.url');

        return 'SmartFarm/1.0 '.($contact !== '' ? "({$contact})" : '');
    }

    private static function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}

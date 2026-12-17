<?php

namespace App\Domains\Weather\Services;

use App\Domains\Weather\Contracts\HistoryProvider;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

/**
 * NASA POWER daily point data (agroclimatology community). Free, public domain.
 * Recent days arrive a few days late; missing values come back as -999.
 */
class NasaPowerClient implements HistoryProvider
{
    private const PARAMETERS = [
        'T2M_MIN' => 'tmin_c', 'T2M_MAX' => 'tmax_c', 'T2M' => 'tmean_c', 'RH2M' => 'humidity',
        'PRECTOTCORR' => 'precip_mm', 'WS2M' => 'wind_ms', 'ALLSKY_SFC_SW_DWN' => 'solar_mj',
    ];

    public function daily(float $latitude, float $longitude, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $response = Http::withHeaders(['User-Agent' => MetNorwayClient::userAgent()])->timeout(60)->retry(2, 3000)
            ->get(config('weather.nasa_power.url'), [
                'parameters' => implode(',', array_keys(self::PARAMETERS)),
                'community' => 'AG',
                'latitude' => round($latitude, 4),
                'longitude' => round($longitude, 4),
                'start' => $from->format('Ymd'),
                'end' => $to->format('Ymd'),
                'format' => 'JSON',
            ]);

        $parameters = $response->json('properties.parameter') ?? [];
        $days = [];
        foreach (self::PARAMETERS as $name => $column) {
            foreach ($parameters[$name] ?? [] as $date => $value) {
                $key = CarbonImmutable::createFromFormat('Ymd', (string) $date)->toDateString();
                $days[$key][$column] = is_numeric($value) && (float) $value > -999 ? (float) $value : null;
            }
        }

        // A day counts only when its temperatures are in; the rest may follow later.
        return array_filter(
            array_map(fn (array $day) => [...array_fill_keys(array_values(self::PARAMETERS), null), ...$day], $days),
            fn (array $day) => $day['tmin_c'] !== null && $day['tmax_c'] !== null,
        );
    }
}

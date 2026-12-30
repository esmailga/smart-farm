<?php

namespace App\Domains\Farms\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Looks up coordinates for a farm address via OpenStreetMap Nominatim (or any
 * compatible endpoint configured in config/map.php).
 */
class AddressGeocoder
{
    /**
     * @return list<array{label: string, latitude: float, longitude: float, bounds: array{0: float, 1: float, 2: float, 3: float}|null}>
     */
    public function search(string $query, string $locale = 'ar'): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        $url = (string) config('map.geocoder.url', '');
        if ($url === '') {
            return [];
        }

        try {
            $response = Http::withHeaders([
                'User-Agent' => (string) config('map.geocoder.user_agent', 'SmartFarm/1.0'),
                'Accept-Language' => $locale === 'ar' ? 'ar,en' : 'en,ar',
            ])
                ->timeout((int) config('map.geocoder.timeout', 6))
                ->acceptJson()
                ->get($url, [
                    'q' => $query,
                    'format' => 'jsonv2',
                    'limit' => 5,
                    'addressdetails' => 1,
                ]);
        } catch (Throwable) {
            return [];
        }

        if (! $response->successful() || ! is_array($response->json())) {
            return [];
        }

        $results = [];
        foreach ($response->json() as $row) {
            if (! is_array($row)) {
                continue;
            }
            $lat = $row['lat'] ?? null;
            $lon = $row['lon'] ?? null;
            if (! GeoJson::validLatitude($lat) || ! GeoJson::validLongitude($lon)) {
                continue;
            }

            $bounds = null;
            if (is_array($row['boundingbox'] ?? null) && count($row['boundingbox']) === 4) {
                [$south, $north, $west, $east] = $row['boundingbox'];
                if (
                    GeoJson::validLatitude($south) && GeoJson::validLatitude($north)
                    && GeoJson::validLongitude($west) && GeoJson::validLongitude($east)
                ) {
                    $bounds = [(float) $west, (float) $south, (float) $east, (float) $north];
                }
            }

            $results[] = [
                'label' => trim((string) ($row['display_name'] ?? sprintf('%.6f, %.6f', (float) $lat, (float) $lon))),
                'latitude' => round((float) $lat, 6),
                'longitude' => round((float) $lon, 6),
                'bounds' => $bounds,
            ];
        }

        return $results;
    }
}

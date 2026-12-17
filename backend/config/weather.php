<?php

/*
 * Weather data (free providers only, see docs/ARCHITECTURE.md §9).
 *
 * MET Norway's terms ask every client to identify itself with a User-Agent that
 * names the application and gives a contact (email address or website). Fill
 * WEATHER_CONTACT before launch; requests are not sent while it is empty.
 */
return [
    'contact' => env('WEATHER_CONTACT', ''),

    'met_norway' => [
        'url' => env('MET_NORWAY_URL', 'https://api.met.no/weatherapi/locationforecast/2.0/complete'),
        'attribution' => 'MET Norway',
    ],

    'nasa_power' => [
        'url' => env('NASA_POWER_URL', 'https://power.larc.nasa.gov/api/temporal/daily/point'),
        'attribution' => 'NASA POWER',
        // Days of past weather loaded the first time a farm's location is seen.
        'backfill_days' => (int) env('NASA_POWER_BACKFILL_DAYS', 400),
    ],

    // Farm coordinates are rounded to this many decimals (2 ≈ 1 km), so nearby farms share one download.
    'round_decimals' => 2,

    // Hourly forecast rows older than this are removed (daily rows are kept).
    'keep_hours_days' => 30,

    // Alerts look this many hours ahead in the forecast.
    'alert_hours' => 72,
];

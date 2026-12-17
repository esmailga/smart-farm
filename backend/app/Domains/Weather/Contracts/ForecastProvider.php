<?php

namespace App\Domains\Weather\Contracts;

use App\Domains\Weather\Support\Forecast;

interface ForecastProvider
{
    /**
     * The forecast for a point, or null when it hasn't changed since $lastModified.
     */
    public function forecast(float $latitude, float $longitude, ?float $elevation, ?string $lastModified): ?Forecast;
}

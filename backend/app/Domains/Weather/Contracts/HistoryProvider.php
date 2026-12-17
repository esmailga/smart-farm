<?php

namespace App\Domains\Weather\Contracts;

use Carbon\CarbonImmutable;

interface HistoryProvider
{
    /**
     * Measured daily weather for a point. Days the provider has no data for yet are left out.
     *
     * @return array<string, array{tmin_c: float|null, tmax_c: float|null, tmean_c: float|null, humidity: float|null, precip_mm: float|null, wind_ms: float|null, solar_mj: float|null}>
     *                                                                                                                                                                                   keyed by Y-m-d
     */
    public function daily(float $latitude, float $longitude, CarbonImmutable $from, CarbonImmutable $to): array;
}

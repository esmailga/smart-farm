<?php

namespace App\Domains\Weather\Support;

use Carbon\CarbonImmutable;

/** A downloaded forecast: its hours, when to ask again, and the point's elevation. */
final class Forecast
{
    /**
     * @param  list<array{time: CarbonImmutable, temp_c: float|null, humidity: float|null, dew_point_c: float|null, wind_ms: float|null, gust_ms: float|null, wind_dir: int|null, cloud_pct: float|null, precip_mm: float|null, period_hours: int, symbol: string|null}>  $hours
     */
    public function __construct(
        public readonly array $hours,
        public readonly ?CarbonImmutable $expiresAt,
        public readonly ?string $lastModified,
        public readonly ?float $elevation,
    ) {}
}

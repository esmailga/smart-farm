<?php

namespace App\Domains\Weather\Support;

/**
 * Starting values per crop for weather alerts, growing degree days and water need.
 * A farm manager can change any of them for their farm (FarmWeatherSetting).
 *
 * - frost_c / heat_c: alert when the forecast air temperature goes at or below / above it.
 * - wind_ms: alert when the gusts (or wind) reach it (m/s; 12 m/s ≈ 43 km/h).
 * - rain_mm: alert when the rain forecast for one day reaches it.
 * - humid_hours: fungal disease risk after this many hours in a row of leaf wetness
 *   (humidity ≥ 90 % or rain) at 10–30 °C.
 * - gdd_base_c: base temperature for growing degree days.
 * - kc_ini / kc_mid / kc_end: crop coefficients (FAO-56) for early growth, full growth
 *   (flowering and fruit) and ripening. Water need = ET0 × Kc.
 *
 * Kc values follow FAO Irrigation and Drainage Paper 56, table 12, where the crop is
 * listed; mango, pomegranate and qat are not listed there, so similar evergreen fruit
 * trees were used, and chili uses the sweet pepper values. Frost and heat limits are where damage starts for each crop.
 */
final class CropWeatherDefaults
{
    public const KEYS = ['frost_c', 'heat_c', 'wind_ms', 'rain_mm', 'humid_hours', 'gdd_base_c', 'kc_ini', 'kc_mid', 'kc_end'];

    /** Allowed range for each value, used to check what a manager enters. */
    public const RANGES = [
        'frost_c' => [-15, 15], 'heat_c' => [20, 60], 'wind_ms' => [3, 40], 'rain_mm' => [5, 300],
        'humid_hours' => [2, 72], 'gdd_base_c' => [0, 25], 'kc_ini' => [0.1, 1.5], 'kc_mid' => [0.1, 1.5], 'kc_end' => [0.1, 1.5],
    ];

    private const GENERAL = [
        'frost_c' => 1.0, 'heat_c' => 40.0, 'wind_ms' => 12.0, 'rain_mm' => 30.0, 'humid_hours' => 10.0,
        'gdd_base_c' => 10.0, 'kc_ini' => 0.7, 'kc_mid' => 0.9, 'kc_end' => 0.8,
    ];

    private const CROPS = [
        'mango' => ['frost_c' => 2, 'heat_c' => 44, 'gdd_base_c' => 12, 'kc_ini' => 0.7, 'kc_mid' => 0.85, 'kc_end' => 0.75],
        'banana' => ['frost_c' => 5, 'heat_c' => 40, 'wind_ms' => 10, 'gdd_base_c' => 14, 'kc_ini' => 0.5, 'kc_mid' => 1.1, 'kc_end' => 1.0],
        'orange' => ['frost_c' => 0, 'heat_c' => 42, 'gdd_base_c' => 13, 'kc_ini' => 0.7, 'kc_mid' => 0.65, 'kc_end' => 0.7],
        'tangerine' => ['frost_c' => 0, 'heat_c' => 42, 'gdd_base_c' => 13, 'kc_ini' => 0.7, 'kc_mid' => 0.65, 'kc_end' => 0.7],
        'date_palm' => ['frost_c' => -3, 'heat_c' => 50, 'wind_ms' => 15, 'gdd_base_c' => 18, 'kc_ini' => 0.9, 'kc_mid' => 0.95, 'kc_end' => 0.95],
        'grape' => ['frost_c' => 0, 'heat_c' => 40, 'gdd_base_c' => 10, 'kc_ini' => 0.3, 'kc_mid' => 0.85, 'kc_end' => 0.45],
        'pomegranate' => ['frost_c' => -5, 'heat_c' => 42, 'gdd_base_c' => 10, 'kc_ini' => 0.6, 'kc_mid' => 0.75, 'kc_end' => 0.6],
        'tomato' => ['frost_c' => 2, 'heat_c' => 35, 'gdd_base_c' => 10, 'kc_ini' => 0.6, 'kc_mid' => 1.15, 'kc_end' => 0.8],
        'potato' => ['frost_c' => 0, 'heat_c' => 32, 'gdd_base_c' => 7, 'kc_ini' => 0.5, 'kc_mid' => 1.15, 'kc_end' => 0.75],
        'onion' => ['frost_c' => -2, 'heat_c' => 38, 'gdd_base_c' => 6, 'kc_ini' => 0.7, 'kc_mid' => 1.05, 'kc_end' => 0.75],
        'cucumber' => ['frost_c' => 3, 'heat_c' => 35, 'gdd_base_c' => 10, 'kc_ini' => 0.6, 'kc_mid' => 1.0, 'kc_end' => 0.75],
        'sweet_pepper' => ['frost_c' => 2, 'heat_c' => 35, 'gdd_base_c' => 10, 'kc_ini' => 0.6, 'kc_mid' => 1.05, 'kc_end' => 0.9],
        'zucchini' => ['frost_c' => 3, 'heat_c' => 35, 'gdd_base_c' => 7, 'kc_ini' => 0.5, 'kc_mid' => 0.95, 'kc_end' => 0.75],
        'chili' => ['frost_c' => 2, 'heat_c' => 35, 'gdd_base_c' => 10, 'kc_ini' => 0.6, 'kc_mid' => 1.05, 'kc_end' => 0.9],
        'carrot' => ['frost_c' => -2, 'heat_c' => 32, 'gdd_base_c' => 3, 'kc_ini' => 0.7, 'kc_mid' => 1.05, 'kc_end' => 0.95],
        'eggplant' => ['frost_c' => 3, 'heat_c' => 38, 'gdd_base_c' => 15, 'kc_ini' => 0.6, 'kc_mid' => 1.05, 'kc_end' => 0.9],
        'coffee' => ['frost_c' => 2, 'heat_c' => 32, 'gdd_base_c' => 10, 'kc_ini' => 0.9, 'kc_mid' => 0.95, 'kc_end' => 0.95],
        'qat' => ['frost_c' => 0, 'heat_c' => 38, 'gdd_base_c' => 10, 'kc_ini' => 0.7, 'kc_mid' => 0.8, 'kc_end' => 0.8],
    ];

    /** @return array<string, float> */
    public static function for(?string $cropCode): array
    {
        return array_map('floatval', [...self::GENERAL, ...(self::CROPS[$cropCode] ?? [])]);
    }

    /**
     * Which Kc applies at a BBCH principal stage: early growth (0–3), full growth (4–7), ripening (8–9).
     */
    public static function kcKey(?string $bbchCode): string
    {
        $stage = (int) ($bbchCode ?? 5);

        return match (true) {
            $stage <= 3 => 'kc_ini',
            $stage <= 7 => 'kc_mid',
            default => 'kc_end',
        };
    }
}

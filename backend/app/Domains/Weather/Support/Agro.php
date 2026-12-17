<?php

namespace App\Domains\Weather\Support;

use App\Domains\Weather\Enums\SprayRating;

/**
 * Agronomic weather calculations: FAO-56 reference evapotranspiration (ET0), growing
 * degree days, spray suitability and leaf-wetness spells.
 */
final class Agro
{
    /** Wind measured at 10 m to the 2 m height FAO-56 uses (eq. 47). */
    public static function windAt2m(float $windAt10m): float
    {
        return $windAt10m * 4.87 / log(67.8 * 10 - 5.42);
    }

    /** Saturation vapour pressure (kPa) at a temperature (°C). */
    public static function saturationVapourPressure(float $t): float
    {
        return 0.6108 * exp(17.27 * $t / ($t + 237.3));
    }

    /** Extraterrestrial radiation Ra (MJ/m²/day) for a latitude and day of the year (eq. 21). */
    public static function extraterrestrialRadiation(float $latitude, int $dayOfYear): float
    {
        $phi = deg2rad($latitude);
        $dr = 1 + 0.033 * cos(2 * M_PI * $dayOfYear / 365);
        $delta = 0.409 * sin(2 * M_PI * $dayOfYear / 365 - 1.39);
        $ws = acos(max(-1.0, min(1.0, -tan($phi) * tan($delta))));

        return 24 * 60 / M_PI * 0.0820 * $dr * ($ws * sin($phi) * sin($delta) + cos($phi) * cos($delta) * sin($ws));
    }

    /** Solar radiation estimated from the daily temperature range (Hargreaves, eq. 50) when it isn't measured. */
    public static function estimatedSolarRadiation(float $tmin, float $tmax, float $latitude, int $dayOfYear, float $krs = 0.16): float
    {
        return $krs * sqrt(max(0.0, $tmax - $tmin)) * self::extraterrestrialRadiation($latitude, $dayOfYear);
    }

    /**
     * FAO-56 Penman-Monteith reference evapotranspiration (mm/day, eq. 6) for a day.
     *
     * @param  float  $humidity  mean relative humidity (%)
     * @param  float  $wind2m  mean wind speed at 2 m (m/s)
     * @param  float|null  $solar  solar radiation (MJ/m²/day); estimated from the temperature range when null
     */
    public static function et0(float $tmin, float $tmax, float $humidity, float $wind2m, ?float $solar, float $elevation, float $latitude, int $dayOfYear): float
    {
        $tmax = max($tmax, $tmin);
        $t = ($tmin + $tmax) / 2;
        $pressure = 101.3 * (((293 - 0.0065 * $elevation) / 293) ** 5.26);
        $gamma = 0.000665 * $pressure;
        $delta = 4098 * self::saturationVapourPressure($t) / (($t + 237.3) ** 2);
        $es = (self::saturationVapourPressure($tmax) + self::saturationVapourPressure($tmin)) / 2;
        $ea = $es * max(0.0, min(100.0, $humidity)) / 100;

        $ra = self::extraterrestrialRadiation($latitude, $dayOfYear);
        $rso = (0.75 + 2e-5 * $elevation) * $ra;
        $rs = $solar ?? self::estimatedSolarRadiation($tmin, $tmax, $latitude, $dayOfYear);
        $rs = min($rs, $rso);
        $rns = 0.77 * $rs;
        $ratio = $rso > 0 ? $rs / $rso : 0.5;
        $rnl = 4.903e-9 * ((($tmax + 273.16) ** 4 + ($tmin + 273.16) ** 4) / 2)
            * (0.34 - 0.14 * sqrt($ea)) * (1.35 * $ratio - 0.35);
        $rn = $rns - $rnl;

        $et0 = (0.408 * $delta * $rn + $gamma * (900 / ($t + 273)) * $wind2m * ($es - $ea))
            / ($delta + $gamma * (1 + 0.34 * $wind2m));

        return max(0.0, round($et0, 2));
    }

    /** Growing degree days for one day (averaging method, never below zero). */
    public static function degreeDays(float $tmin, float $tmax, float $base): float
    {
        return max(0.0, ($tmin + $tmax) / 2 - $base);
    }

    /**
     * How suitable an hour is for spraying: little wind but not dead calm, no rain in
     * the next 6 hours, not too hot.
     *
     * @param  float  $rainNext6h  rain (mm) in this hour and the 5 that follow
     */
    public static function sprayRating(?float $temp, ?float $wind, ?float $humidity, float $rainNext6h, float $rainNext2h): SprayRating
    {
        if ($rainNext2h >= 0.2 || ($wind !== null && $wind > 5.5) || ($temp !== null && $temp > 35)) {
            return SprayRating::Poor;
        }
        if ($rainNext6h >= 0.2 || ($wind !== null && ($wind < 0.8 || $wind > 4.0)) || ($temp !== null && ($temp > 30 || $temp < 5))
            || ($humidity !== null && $humidity < 40)) {
            return SprayRating::Marginal;
        }

        return SprayRating::Good;
    }

    /** Whether an hour counts as leaf wetness for fungal disease risk. */
    public static function leafWet(?float $temp, ?float $humidity, ?float $precip): bool
    {
        if ($temp === null || $temp < 10 || $temp > 30) {
            return false;
        }

        return ($humidity !== null && $humidity >= 90) || ($precip !== null && $precip >= 0.1);
    }
}

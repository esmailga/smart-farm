<?php

namespace App\Domains\Weather\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** A weather risk found in the forecast. */
enum WeatherAlertKind: string implements HasLabel
{
    use TranslatableEnum;

    case Frost = 'frost';
    case Heat = 'heat';
    case Wind = 'wind';
    case HeavyRain = 'heavy_rain';
    case DiseaseRisk = 'disease_risk';

    public static function translationKey(): string
    {
        return 'enums.weather_alert_kind';
    }

    /** Disease-risk alerts also go to the farm's agricultural doctors. */
    public function forDoctors(): bool
    {
        return $this === self::DiseaseRisk;
    }
}

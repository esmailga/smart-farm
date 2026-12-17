<?php

namespace App\Domains\Weather\Support;

use App\Domains\Weather\Enums\WeatherAlertKind;
use App\Domains\Weather\Models\WeatherAlert;

/** Sentences for weather alerts, in the current language. */
final class WeatherText
{
    public static function alert(WeatherAlert $alert, ?string $crop, ?string $timezone): string
    {
        $tz = $timezone ?: 'Asia/Aden';
        $value = self::number($alert->value);
        $limit = self::number($alert->threshold);

        $text = __("notifications.weather_alert.{$alert->kind->value}", [
            'date' => $alert->local_date->locale(app()->getLocale())->translatedFormat('l j F'),
            'from' => $alert->starts_at->setTimezone($tz)->format('H:i'),
            'to' => $alert->ends_at->setTimezone($tz)->format('H:i'),
            'value' => $alert->kind === WeatherAlertKind::Wind ? self::number($alert->value * 3.6) : $value,
            'limit' => $alert->kind === WeatherAlertKind::Wind ? self::number($alert->threshold * 3.6) : $limit,
        ]);

        return $crop ? __('notifications.weather_alert.for_crop', ['text' => $text, 'crop' => $crop]) : $text;
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
    }
}

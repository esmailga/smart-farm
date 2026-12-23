<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The one rule for which day it is. The server's clock runs on UTC, so between midnight and
 * 3 AM in Yemen it is still on the day before: a date people see or enter always goes by the
 * clock of their farm or organization (Farm::today() and Organization::today()).
 */
class LocalDay
{
    public const DEFAULT_TIMEZONE = 'Asia/Aden';

    /** The date there now, as midnight in the app's own time, the way date columns are read. */
    public static function in(?string $timezone): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now($timezone ?: self::DEFAULT_TIMEZONE)->toDateString());
    }

    /** The time there, as typed into a panel's date and time field: its limits are compared with what was typed. */
    public static function clock(CarbonInterface $at, ?string $timezone): string
    {
        return $at->toImmutable()->setTimezone($timezone ?: self::DEFAULT_TIMEZONE)->format('Y-m-d H:i:s');
    }

    /** When something done on a date there happened: now when it was today, and noon on an earlier day. */
    public static function moment(string $date, ?string $timezone): CarbonImmutable
    {
        return $date === self::in($timezone)->toDateString()
            ? CarbonImmutable::now()
            : CarbonImmutable::parse("{$date} 12:00", $timezone ?: self::DEFAULT_TIMEZONE)->utc();
    }
}

<?php

namespace App\Domains\Calendar\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

enum CalendarMode: string implements HasLabel
{
    use TranslatableEnum;

    /** Stages start and end a number of days after the reference date. */
    case Days = 'days';
    /** Stages fall in months of the year (1-12), e.g. dates at Khalal in June to July. */
    case Months = 'months';

    public static function translationKey(): string
    {
        return 'enums.calendar_mode';
    }
}

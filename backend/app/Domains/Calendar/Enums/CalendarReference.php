<?php

namespace App\Domains\Calendar\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

enum CalendarReference: string implements HasLabel
{
    use TranslatableEnum;

    /** Day 0 is the plant's planting date (vegetables and other annual crops). */
    case Planting = 'planting';
    /** Day 0 is the start of the farm's season (trees and other perennial crops). */
    case Season = 'season';
    /** Day 0 is the last cut, or the season start before the first one (qat, which regrows after every cut). */
    case Cut = 'cut';

    public static function translationKey(): string
    {
        return 'enums.calendar_reference';
    }
}

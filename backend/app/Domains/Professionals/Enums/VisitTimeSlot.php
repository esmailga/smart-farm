<?php

namespace App\Domains\Professionals\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** Preferred part of the day for a requested on-site visit. */
enum VisitTimeSlot: string implements HasLabel
{
    use TranslatableEnum;

    case Morning = 'morning';
    case Afternoon = 'afternoon';
    case Anytime = 'anytime';

    public static function translationKey(): string
    {
        return 'enums.visit_time_slot';
    }
}

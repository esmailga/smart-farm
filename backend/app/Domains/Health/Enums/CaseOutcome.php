<?php

namespace App\Domains\Health\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** How a case ended. */
enum CaseOutcome: string implements HasLabel
{
    use TranslatableEnum;

    case Resolved = 'resolved';
    case NotAProblem = 'not_a_problem';
    case PlantsLost = 'plants_lost';
    case Other = 'other';

    public static function translationKey(): string
    {
        return 'enums.case_outcome';
    }
}

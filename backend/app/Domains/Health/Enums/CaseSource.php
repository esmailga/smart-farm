<?php

namespace App\Domains\Health\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** How a case was opened. */
enum CaseSource: string implements HasLabel
{
    use TranslatableEnum;

    case Report = 'report';
    case Inspection = 'inspection';
    case Alert = 'alert';

    public static function translationKey(): string
    {
        return 'enums.case_source';
    }
}

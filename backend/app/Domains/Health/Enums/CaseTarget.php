<?php

namespace App\Domains\Health\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** What a health case is about: chosen plants, or an area (section, block, row...). */
enum CaseTarget: string implements HasLabel
{
    use TranslatableEnum;

    case Plants = 'plants';
    case Area = 'area';

    public static function translationKey(): string
    {
        return 'enums.case_target';
    }
}

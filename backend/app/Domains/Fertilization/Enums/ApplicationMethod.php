<?php

namespace App\Domains\Fertilization\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** How a fertilizer is applied. */
enum ApplicationMethod: string implements HasLabel
{
    use TranslatableEnum;

    case Soil = 'soil';
    case Fertigation = 'fertigation';
    case Foliar = 'foliar';

    public static function translationKey(): string
    {
        return 'enums.application_method';
    }
}

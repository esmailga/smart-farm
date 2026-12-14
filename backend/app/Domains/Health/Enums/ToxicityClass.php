<?php

namespace App\Domains\Health\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** WHO hazard class printed on pesticide labels. */
enum ToxicityClass: string implements HasLabel
{
    use TranslatableEnum;

    case Ia = 'ia';
    case Ib = 'ib';
    case Ii = 'ii';
    case Iii = 'iii';
    case U = 'u';

    public static function translationKey(): string
    {
        return 'enums.toxicity_class';
    }
}

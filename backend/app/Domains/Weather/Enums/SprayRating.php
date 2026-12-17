<?php

namespace App\Domains\Weather\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** How suitable an hour is for spraying. */
enum SprayRating: string implements HasLabel
{
    use TranslatableEnum;

    case Good = 'good';
    case Marginal = 'marginal';
    case Poor = 'poor';

    public static function translationKey(): string
    {
        return 'enums.spray_rating';
    }
}

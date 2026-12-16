<?php

namespace App\Domains\Harvest\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** Skin colour of a sample fruit, from green to fully coloured. */
enum FruitColour: string implements HasLabel
{
    use TranslatableEnum;

    case Green = 'green';
    case Breaking = 'breaking';
    case Coloured = 'coloured';
    case FullColour = 'full_colour';

    public static function translationKey(): string
    {
        return 'enums.fruit_colour';
    }
}

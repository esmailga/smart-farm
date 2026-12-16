<?php

namespace App\Domains\Harvest\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** Stage at which fruit (or flowers) were counted. */
enum FruitStage: string implements HasLabel
{
    use TranslatableEnum;

    case Flower = 'flower';
    case FruitSet = 'fruit_set';
    case Young = 'young';
    case Mature = 'mature';
    case Ripe = 'ripe';

    public static function translationKey(): string
    {
        return 'enums.fruit_stage';
    }
}

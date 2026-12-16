<?php

namespace App\Domains\Harvest\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** Where a tagged sample fruit is in its life. */
enum FruitStatus: string implements HasLabel
{
    use TranslatableEnum;

    case Growing = 'growing';
    case Harvested = 'harvested';
    case Dropped = 'dropped';
    case Damaged = 'damaged';
    case Removed = 'removed';

    public static function translationKey(): string
    {
        return 'enums.fruit_status';
    }
}

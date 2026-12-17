<?php

namespace App\Domains\Farms\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** Sword suckers (narrow leaves, deep) make good followers; water suckers (broad leaves) are weak. */
enum SuckerType: string implements HasLabel
{
    use TranslatableEnum;

    case Sword = 'sword';
    case Water = 'water';

    public static function translationKey(): string
    {
        return 'enums.sucker_type';
    }
}

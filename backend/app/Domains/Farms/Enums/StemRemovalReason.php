<?php

namespace App\Domains\Farms\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** Why a stem is no longer on its mat. */
enum StemRemovalReason: string implements HasLabel
{
    use TranslatableEnum;

    case Harvested = 'harvested';
    case Desuckered = 'desuckered';
    case Died = 'died';
    case Toppled = 'toppled';
    case Other = 'other';

    public static function translationKey(): string
    {
        return 'enums.stem_removal_reason';
    }
}

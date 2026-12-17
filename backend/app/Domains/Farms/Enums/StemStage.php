<?php

namespace App\Domains\Farms\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** Where a stem is in its one crop cycle. */
enum StemStage: string implements HasLabel
{
    use TranslatableEnum;

    case Growing = 'growing';
    case BunchEmerged = 'bunch_emerged';
    case Ready = 'ready';
    case Harvested = 'harvested';

    public static function translationKey(): string
    {
        return 'enums.stem_stage';
    }
}

<?php

namespace App\Domains\Analysis\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

enum SoilTexture: string implements HasLabel
{
    use TranslatableEnum;

    case Sand = 'sand';
    case LoamySand = 'loamy_sand';
    case SandyLoam = 'sandy_loam';
    case Loam = 'loam';
    case SiltLoam = 'silt_loam';
    case ClayLoam = 'clay_loam';
    case SiltyClay = 'silty_clay';
    case Clay = 'clay';

    public static function translationKey(): string
    {
        return 'enums.soil_texture';
    }
}

<?php

namespace App\Domains\Irrigation\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** How the trees are watered. */
enum IrrigationMethod: string implements HasLabel
{
    use TranslatableEnum;

    case Drip = 'drip';
    case Sprinkler = 'sprinkler';
    case Flood = 'flood';
    case Tanker = 'tanker';
    case Manual = 'manual';
    case RainFed = 'rain_fed';

    public static function translationKey(): string
    {
        return 'enums.irrigation_method';
    }
}

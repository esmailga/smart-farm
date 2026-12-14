<?php

namespace App\Domains\Health\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** How a treatment is applied to plants. */
enum TreatmentMethod: string implements HasLabel
{
    use TranslatableEnum;

    case Spray = 'spray';
    case Drench = 'drench';
    case Injection = 'injection';
    case Fertigation = 'fertigation';
    case SoilApplication = 'soil_application';
    case Dusting = 'dusting';
    case TrunkPaint = 'trunk_paint';
    case Trap = 'trap';

    public static function translationKey(): string
    {
        return 'enums.treatment_method';
    }
}

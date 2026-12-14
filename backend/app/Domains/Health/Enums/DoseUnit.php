<?php

namespace App\Domains\Health\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** How a dose is given: per litre of spray mix, per plant, or per hectare. */
enum DoseUnit: string implements HasLabel
{
    use TranslatableEnum;

    case MlPerL = 'ml_per_l';
    case GPerL = 'g_per_l';
    case MlPerPlant = 'ml_per_plant';
    case GPerPlant = 'g_per_plant';
    case LPerHa = 'l_per_ha';
    case KgPerHa = 'kg_per_ha';
    case PcsPerHa = 'pcs_per_ha';

    public static function translationKey(): string
    {
        return 'enums.dose_unit';
    }
}

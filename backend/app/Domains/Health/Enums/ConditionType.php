<?php

namespace App\Domains\Health\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** Kind of health problem in the knowledge base. */
enum ConditionType: string implements HasLabel
{
    use TranslatableEnum;

    case Fungal = 'fungal';
    case Bacterial = 'bacterial';
    case Viral = 'viral';
    case Pest = 'pest';
    case NutrientDeficiency = 'nutrient_deficiency';
    case Physiological = 'physiological';
    case Weed = 'weed';

    public static function translationKey(): string
    {
        return 'enums.condition_type';
    }
}

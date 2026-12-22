<?php

namespace App\Domains\Professionals\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** What an organization needs an engineer for. */
enum EngineerNeed: string implements HasLabel
{
    use TranslatableEnum;

    case Irrigation = 'irrigation';
    case Fertilization = 'fertilization';
    case CropStages = 'crop_stages';
    case Equipment = 'equipment';
    case Other = 'other';

    public static function translationKey(): string
    {
        return 'enums.engineer_need';
    }
}

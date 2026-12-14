<?php

namespace App\Domains\Equipment\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum EquipmentStatus: string implements HasColor, HasLabel
{
    use TranslatableEnum;

    case Active = 'active';
    case InRepair = 'in_repair';
    case Retired = 'retired';

    public static function translationKey(): string
    {
        return 'enums.equipment_status';
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Active => 'success',
            self::InRepair => 'warning',
            self::Retired => 'gray',
        };
    }
}

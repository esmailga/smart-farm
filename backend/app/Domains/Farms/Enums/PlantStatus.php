<?php

namespace App\Domains\Farms\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum PlantStatus: string implements HasColor, HasLabel
{
    use TranslatableEnum;

    case Healthy = 'healthy';
    case UnderTreatment = 'under_treatment';
    case Dead = 'dead';
    case Removed = 'removed';
    case Replanted = 'replanted';

    public static function translationKey(): string
    {
        return 'enums.plant_status';
    }

    public function color(): string
    {
        return match ($this) {
            self::Healthy => '#16a34a',
            self::UnderTreatment => '#f59e0b',
            self::Dead => '#dc2626',
            self::Removed => '#78716c',
            self::Replanted => '#2563eb',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Healthy => 'success',
            self::UnderTreatment => 'warning',
            self::Dead => 'danger',
            self::Removed => 'gray',
            self::Replanted => 'info',
        };
    }
}

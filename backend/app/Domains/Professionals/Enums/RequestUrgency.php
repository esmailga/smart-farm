<?php

namespace App\Domains\Professionals\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum RequestUrgency: string implements HasColor, HasLabel
{
    use TranslatableEnum;

    case Low = 'low';
    case Normal = 'normal';
    case Urgent = 'urgent';

    public static function translationKey(): string
    {
        return 'enums.request_urgency';
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Low => 'gray',
            self::Normal => 'info',
            self::Urgent => 'danger',
        };
    }
}

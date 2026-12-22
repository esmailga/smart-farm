<?php

namespace App\Domains\Analysis\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** How a number compares with the platform's range. */
enum Level: string implements HasColor, HasLabel
{
    use TranslatableEnum;

    case Low = 'low';
    case Suitable = 'suitable';
    case High = 'high';

    public static function translationKey(): string
    {
        return 'enums.test_level';
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Low => 'warning',
            self::Suitable => 'success',
            self::High => 'danger',
        };
    }
}

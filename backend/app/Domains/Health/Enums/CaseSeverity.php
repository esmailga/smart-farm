<?php

namespace App\Domains\Health\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** How bad the problem is. */
enum CaseSeverity: string implements HasColor, HasLabel
{
    use TranslatableEnum;

    case Low = 'low';
    case Moderate = 'moderate';
    case Severe = 'severe';
    case Critical = 'critical';

    public static function translationKey(): string
    {
        return 'enums.case_severity';
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Low => 'gray',
            self::Moderate => 'warning',
            self::Severe, self::Critical => 'danger',
        };
    }
}

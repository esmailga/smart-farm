<?php

namespace App\Domains\Health\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** How sure the doctor is. */
enum DiagnosisConfidence: string implements HasColor, HasLabel
{
    use TranslatableEnum;

    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';

    public static function translationKey(): string
    {
        return 'enums.diagnosis_confidence';
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Low => 'gray',
            self::Medium => 'warning',
            self::High => 'success',
        };
    }
}

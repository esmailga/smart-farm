<?php

namespace App\Domains\Health\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** How sure the doctor is. */
enum DiagnosisConfidence: string implements HasLabel
{
    use TranslatableEnum;

    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';

    public static function translationKey(): string
    {
        return 'enums.diagnosis_confidence';
    }
}

<?php

namespace App\Domains\Health\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** A diagnosis stays provisional until confirmed (often by a lab result) or ruled out. */
enum DiagnosisStatus: string implements HasColor, HasLabel
{
    use TranslatableEnum;

    case Provisional = 'provisional';
    case Confirmed = 'confirmed';
    case RuledOut = 'ruled_out';

    public static function translationKey(): string
    {
        return 'enums.diagnosis_status';
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Provisional => 'warning',
            self::Confirmed => 'success',
            self::RuledOut => 'gray',
        };
    }
}

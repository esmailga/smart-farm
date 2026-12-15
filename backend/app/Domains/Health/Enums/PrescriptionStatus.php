<?php

namespace App\Domains\Health\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** A draft can change; a signed version is final and is replaced by a new version. */
enum PrescriptionStatus: string implements HasColor, HasLabel
{
    use TranslatableEnum;

    case Draft = 'draft';
    case Signed = 'signed';
    case Completed = 'completed';
    case Superseded = 'superseded';
    case Cancelled = 'cancelled';

    public static function translationKey(): string
    {
        return 'enums.prescription_status';
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Draft => 'warning',
            self::Signed => 'success',
            self::Completed => 'info',
            self::Superseded, self::Cancelled => 'gray',
        };
    }
}

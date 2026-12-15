<?php

namespace App\Domains\Health\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** Where a case is in the doctor's workflow. */
enum CaseStatus: string implements HasColor, HasLabel
{
    use TranslatableEnum;

    case Open = 'open';
    case Diagnosing = 'diagnosing';
    case Treating = 'treating';
    case Monitoring = 'monitoring';
    case Closed = 'closed';

    public static function translationKey(): string
    {
        return 'enums.case_status';
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Open => 'danger',
            self::Diagnosing => 'warning',
            self::Treating => 'info',
            self::Monitoring => 'primary',
            self::Closed => 'gray',
        };
    }

    public function isActive(): bool
    {
        return $this !== self::Closed;
    }
}

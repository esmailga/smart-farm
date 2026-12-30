<?php

namespace App\Domains\Professionals\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum VisitRequestStatus: string implements HasColor, HasLabel
{
    use TranslatableEnum;

    case Open = 'open';
    case Scheduled = 'scheduled';
    case Completed = 'completed';
    case Declined = 'declined';
    case Cancelled = 'cancelled';

    public static function translationKey(): string
    {
        return 'enums.visit_request_status';
    }

    /** Visit is still active (can be scheduled, completed, or cancelled). */
    public function isActive(): bool
    {
        return in_array($this, [self::Open, self::Scheduled], true);
    }

    /** Waiting for platform admin scheduling. */
    public function waitsForPlatform(): bool
    {
        return $this === self::Open;
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Open => 'warning',
            self::Scheduled => 'info',
            self::Completed => 'success',
            self::Declined => 'danger',
            self::Cancelled => 'gray',
        };
    }
}

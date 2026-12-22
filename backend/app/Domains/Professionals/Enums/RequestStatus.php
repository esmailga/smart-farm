<?php

namespace App\Domains\Professionals\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum RequestStatus: string implements HasColor, HasLabel
{
    use TranslatableEnum;

    case Open = 'open';
    case Assigned = 'assigned';
    case ReplacementRequested = 'replacement_requested';
    case ReleaseRequested = 'release_requested';
    case Released = 'released';
    case Declined = 'declined';
    case Cancelled = 'cancelled';

    public static function translationKey(): string
    {
        return 'enums.request_status';
    }

    /** Someone from the platform is working for the organization under this request. */
    public function hasProfessional(): bool
    {
        return in_array($this, [self::Assigned, self::ReplacementRequested, self::ReleaseRequested], true);
    }

    /** The platform admin has something to do. */
    public function waitsForPlatform(): bool
    {
        return in_array($this, [self::Open, self::ReplacementRequested, self::ReleaseRequested], true);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Open, self::ReplacementRequested, self::ReleaseRequested => 'warning',
            self::Assigned => 'success',
            self::Declined => 'danger',
            self::Released, self::Cancelled => 'gray',
        };
    }
}

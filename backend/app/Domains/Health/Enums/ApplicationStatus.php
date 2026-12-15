<?php

namespace App\Domains\Health\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** One planned application of a prescription. */
enum ApplicationStatus: string implements HasColor, HasLabel
{
    use TranslatableEnum;

    case Pending = 'pending';
    case Done = 'done';
    case Cancelled = 'cancelled';

    public static function translationKey(): string
    {
        return 'enums.application_status';
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Done => 'success',
            self::Cancelled => 'gray',
        };
    }
}

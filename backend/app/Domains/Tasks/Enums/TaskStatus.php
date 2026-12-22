<?php

namespace App\Domains\Tasks\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** Where a task stands. */
enum TaskStatus: string implements HasColor, HasLabel
{
    use TranslatableEnum;

    case Open = 'open';
    case Done = 'done';
    case Cancelled = 'cancelled';

    public static function translationKey(): string
    {
        return 'enums.task_status';
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Open => 'info',
            self::Done => 'success',
            self::Cancelled => 'gray',
        };
    }
}

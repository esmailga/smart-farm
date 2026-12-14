<?php

namespace App\Domains\Tasks\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** Where a task stands. */
enum TaskStatus: string implements HasLabel
{
    use TranslatableEnum;

    case Open = 'open';
    case Done = 'done';
    case Cancelled = 'cancelled';

    public static function translationKey(): string
    {
        return 'enums.task_status';
    }
}

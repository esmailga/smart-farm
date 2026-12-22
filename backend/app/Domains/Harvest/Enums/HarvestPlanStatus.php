<?php

namespace App\Domains\Harvest\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** Whether a planned harvest is still to come, was done or was dropped. */
enum HarvestPlanStatus: string implements HasColor, HasLabel
{
    use TranslatableEnum;

    case Planned = 'planned';
    case Done = 'done';
    case Cancelled = 'cancelled';

    public static function translationKey(): string
    {
        return 'enums.harvest_plan_status';
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Planned => 'info',
            self::Done => 'success',
            self::Cancelled => 'gray',
        };
    }
}

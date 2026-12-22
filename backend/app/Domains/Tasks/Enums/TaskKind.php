<?php

namespace App\Domains\Tasks\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** What the task is for. */
enum TaskKind: string implements HasLabel
{
    use TranslatableEnum;

    case General = 'general';
    case Fertilizer = 'fertilizer';
    case Maintenance = 'maintenance';
    case Treatment = 'treatment';
    case FollowUp = 'follow_up';
    case Harvest = 'harvest';
    case Irrigation = 'irrigation';
    case Desuckering = 'desuckering';
    case Sampling = 'sampling';

    /** Created by the system and finished on their own page, never picked by hand. */
    public function isManaged(): bool
    {
        return in_array($this, [self::Treatment, self::FollowUp, self::Sampling], true);
    }

    public static function translationKey(): string
    {
        return 'enums.task_kind';
    }
}

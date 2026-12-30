<?php

namespace App\Domains\Tasks\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** What the task is for. */
enum TaskKind: string implements HasColor, HasLabel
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

    /** Area colour key in AreaColors::COLORS for this task category. */
    public function area(): string
    {
        return match ($this) {
            self::General => 'tasks',
            self::Fertilizer => 'fertilizer',
            self::Maintenance => 'equipment',
            self::Treatment, self::FollowUp => 'health',
            self::Harvest => 'harvest',
            self::Irrigation => 'water',
            self::Desuckering => 'crops',
            self::Sampling => 'soil',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::General => 'gray',
            self::Fertilizer => 'area_fertilizer',
            self::Maintenance => 'area_equipment',
            self::Treatment, self::FollowUp => 'area_health',
            self::Harvest => 'area_harvest',
            self::Irrigation => 'area_water',
            self::Desuckering => 'area_crops',
            self::Sampling => 'area_soil',
        };
    }
}

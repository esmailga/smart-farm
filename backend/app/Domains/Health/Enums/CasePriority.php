<?php

namespace App\Domains\Health\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** How soon a doctor should look. */
enum CasePriority: string implements HasColor, HasLabel
{
    use TranslatableEnum;

    case Normal = 'normal';
    case Urgent = 'urgent';

    public static function translationKey(): string
    {
        return 'enums.case_priority';
    }

    public function getColor(): string
    {
        return $this === self::Urgent ? 'danger' : 'gray';
    }
}

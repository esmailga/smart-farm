<?php

namespace App\Domains\Professionals\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum ProfessionalStatus: string implements HasColor, HasLabel
{
    use TranslatableEnum;

    case Active = 'active';
    case Withdrawn = 'withdrawn';

    public static function translationKey(): string
    {
        return 'enums.professional_status';
    }

    public function getColor(): string
    {
        return $this === self::Active ? 'success' : 'danger';
    }
}

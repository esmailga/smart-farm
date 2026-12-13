<?php

namespace App\Domains\Tenancy\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

enum MembershipType: string implements HasLabel
{
    use TranslatableEnum;

    case Member = 'member';
    case Consultant = 'consultant';

    public static function translationKey(): string
    {
        return 'enums.membership_type';
    }
}

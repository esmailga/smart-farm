<?php

namespace App\Domains\Tenancy\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

enum MembershipStatus: string implements HasLabel
{
    use TranslatableEnum;

    case Invited = 'invited';
    case Active = 'active';
    case Suspended = 'suspended';

    public static function translationKey(): string
    {
        return 'enums.membership_status';
    }
}

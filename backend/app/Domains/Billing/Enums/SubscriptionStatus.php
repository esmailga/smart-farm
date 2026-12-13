<?php

namespace App\Domains\Billing\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

enum SubscriptionStatus: string implements HasLabel
{
    use TranslatableEnum;

    case Pending = 'pending';     // waiting for manual payment approval
    case Trial = 'trial';
    case Active = 'active';
    case Grace = 'grace';         // expired, still usable during grace period
    case Expired = 'expired';     // read-only, data is never deleted
    case Cancelled = 'cancelled';

    public static function translationKey(): string
    {
        return 'enums.subscription_status';
    }

    /** Statuses that grant the package's features. */
    public function grantsAccess(): bool
    {
        return in_array($this, [self::Trial, self::Active, self::Grace], true);
    }
}

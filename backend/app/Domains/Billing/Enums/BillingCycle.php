<?php

namespace App\Domains\Billing\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

enum BillingCycle: string implements HasLabel
{
    use TranslatableEnum;

    case Monthly = 'monthly';
    case Yearly = 'yearly';

    public static function translationKey(): string
    {
        return 'enums.billing_cycle';
    }
}

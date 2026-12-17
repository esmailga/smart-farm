<?php

namespace App\Domains\Billing\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

enum PaymentStatus: string implements HasLabel
{
    use TranslatableEnum;

    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public static function translationKey(): string
    {
        return 'enums.payment_status';
    }
}

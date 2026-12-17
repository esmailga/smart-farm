<?php

namespace App\Domains\Billing\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

enum InvoiceStatus: string implements HasLabel
{
    use TranslatableEnum;

    case Unpaid = 'unpaid';
    case Paid = 'paid';
    case Cancelled = 'cancelled';

    public static function translationKey(): string
    {
        return 'enums.invoice_status';
    }
}

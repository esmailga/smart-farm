<?php

namespace App\Domains\Billing\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

enum PaymentMethod: string implements HasLabel
{
    use TranslatableEnum;

    case BankTransfer = 'bank_transfer';
    case ExchangeOffice = 'exchange_office';
    case Cash = 'cash';
    case Other = 'other';

    public static function translationKey(): string
    {
        return 'enums.payment_method';
    }
}

<?php

namespace App\Domains\Billing\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

enum InvoiceKind: string implements HasLabel
{
    use TranslatableEnum;

    case New = 'new';
    case Renewal = 'renewal';
    case Change = 'change';

    public static function translationKey(): string
    {
        return 'enums.invoice_kind';
    }
}

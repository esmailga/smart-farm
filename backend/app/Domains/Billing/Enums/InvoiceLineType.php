<?php

namespace App\Domains\Billing\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

enum InvoiceLineType: string implements HasLabel
{
    use TranslatableEnum;

    case Package = 'package';
    case Addon = 'addon';
    case Discount = 'discount';

    public static function translationKey(): string
    {
        return 'enums.invoice_line_type';
    }
}

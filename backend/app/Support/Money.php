<?php

namespace App\Support;

/** Amounts in Yemeni rials, written the same way on screens, invoices and emails. */
final class Money
{
    public static function format(string|int|float|null $amount, bool $withCurrency = true): string
    {
        $value = (float) ($amount ?? 0);
        $decimals = abs($value - round($value)) < 0.005 ? 0 : 2;
        $number = number_format($value, $decimals);

        return $withCurrency ? __('billing.amount', ['amount' => $number]) : $number;
    }
}

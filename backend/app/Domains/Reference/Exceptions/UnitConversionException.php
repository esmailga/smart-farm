<?php

namespace App\Domains\Reference\Exceptions;

use InvalidArgumentException;

class UnitConversionException extends InvalidArgumentException
{
    public static function unknownUnit(string $code): self
    {
        return new self("Unknown unit [{$code}].");
    }

    public static function dimensionMismatch(string $from, string $to): self
    {
        return new self("Cannot convert [{$from}] to [{$to}]: different dimensions.");
    }

    public static function notAdjustable(string $code): self
    {
        return new self("Unit [{$code}] has a fixed size and cannot be changed per organization or farm.");
    }
}

<?php

namespace App\Domains\Reference\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** Physical dimension of a quantity, each with exactly one canonical (base) unit. */
enum Dimension: string implements HasLabel
{
    use TranslatableEnum;

    case Mass = 'mass';             // base: kg
    case Volume = 'volume';         // base: l
    case Length = 'length';         // base: m
    case Area = 'area';             // base: m2
    case Temperature = 'temperature'; // base: c
    case Count = 'count';           // base: pcs
    case Duration = 'duration';     // base: h

    public static function translationKey(): string
    {
        return 'enums.dimension';
    }

    public function baseUnitCode(): string
    {
        return match ($this) {
            self::Mass => 'kg',
            self::Volume => 'l',
            self::Length => 'm',
            self::Area => 'm2',
            self::Temperature => 'c',
            self::Count => 'pcs',
            self::Duration => 'h',
        };
    }
}

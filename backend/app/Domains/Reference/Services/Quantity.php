<?php

namespace App\Domains\Reference\Services;

/**
 * A measured value as entered by the user, plus its canonical (base unit) value.
 * Domain tables store all four: value, unit_code, base_value, base_unit_code.
 */
final readonly class Quantity
{
    public function __construct(
        public string $value,
        public string $unitCode,
        public string $baseValue,
        public string $baseUnitCode,
    ) {}
}

<?php

namespace App\Domains\Reference\Services;

use App\Domains\Reference\Exceptions\UnitConversionException;
use App\Domains\Reference\Models\Unit;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/**
 * Converts quantities between units with decimal arithmetic (brick/math), so values
 * never pick up floating-point noise.
 *
 * Results are rounded to 6 decimal places: enough for any farm quantity, and it
 * absorbs the tiny error of non-terminating factors (e.g. °F, minutes).
 */
class UnitConverter
{
    private const SCALE = 6;

    private const INTERNAL_SCALE = 18;

    /** @var array<string, Collection<string, Unit>> */
    private array $cache = [];

    public function toBase(string|int|float $value, string $unitCode, ?string $organizationId = null): Quantity
    {
        $unit = $this->unit($unitCode, $organizationId);
        $base = BigDecimal::of((string) $value)
            ->multipliedBy($unit->to_base_factor)
            ->plus($unit->to_base_offset)
            ->toScale(self::SCALE, RoundingMode::HalfUp)
            ->strippedOfTrailingZeros();

        return new Quantity((string) $value, $unit->code, (string) $base, $unit->dimension->baseUnitCode());
    }

    public function convert(string|int|float $value, string $fromCode, string $toCode, ?string $organizationId = null): string
    {
        $from = $this->unit($fromCode, $organizationId);
        $to = $this->unit($toCode, $organizationId);

        if ($from->dimension !== $to->dimension) {
            throw UnitConversionException::dimensionMismatch($fromCode, $toCode);
        }

        $base = BigDecimal::of((string) $value)
            ->multipliedBy($from->to_base_factor)
            ->plus($from->to_base_offset);

        $result = $base->minus($to->to_base_offset)
            ->dividedBy($to->to_base_factor, self::INTERNAL_SCALE, RoundingMode::HalfUp)
            ->toScale(self::SCALE, RoundingMode::HalfUp)
            ->strippedOfTrailingZeros();

        return (string) $result;
    }

    public function unit(string $code, ?string $organizationId = null): Unit
    {
        $units = $this->cache[$organizationId ?? ''] ??= Unit::query()
            ->whereNull('organization_id')
            ->when($organizationId, fn ($q) => $q->orWhere('organization_id', $organizationId))
            ->orderByRaw('organization_id IS NULL') // organization units override global ones
            ->get()
            ->unique('code')
            ->keyBy('code');

        return $units->get($code) ?? throw UnitConversionException::unknownUnit($code);
    }

    public function flush(): void
    {
        $this->cache = [];
    }
}

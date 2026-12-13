<?php

namespace App\Domains\Reference\Services;

use App\Domains\Reference\Exceptions\UnitConversionException;
use App\Domains\Reference\Models\Unit;
use App\Domains\Reference\Models\UnitOverride;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/**
 * Converts quantities between units with decimal arithmetic (brick/math), so values
 * never pick up floating-point noise.
 *
 * Results are rounded to 6 decimal places: enough for any farm quantity, and it
 * absorbs the tiny error of non-terminating factors (e.g. °F, minutes).
 *
 * Adjustable units (local units such as the Yemeni libnah) can have a different size
 * per organization or per farm. The size used is, in order: the farm's value, the
 * organization's value, the global value.
 */
class UnitConverter
{
    private const SCALE = 6;

    private const INTERNAL_SCALE = 18;

    /** @var array<string, Collection<string, Unit>> */
    private array $units = [];

    /** @var array<string, string> */
    private array $factors = [];

    public function toBase(string|int|float $value, string $unitCode, ?string $organizationId = null, ?string $farmId = null): Quantity
    {
        $unit = $this->unit($unitCode, $organizationId);
        $base = BigDecimal::of((string) $value)
            ->multipliedBy($this->factor($unit, $organizationId, $farmId))
            ->plus($unit->to_base_offset)
            ->toScale(self::SCALE, RoundingMode::HalfUp)
            ->strippedOfTrailingZeros();

        return new Quantity((string) $value, $unit->code, (string) $base, $unit->dimension->baseUnitCode());
    }

    public function convert(string|int|float $value, string $fromCode, string $toCode, ?string $organizationId = null, ?string $farmId = null): string
    {
        $from = $this->unit($fromCode, $organizationId);
        $to = $this->unit($toCode, $organizationId);

        if ($from->dimension !== $to->dimension) {
            throw UnitConversionException::dimensionMismatch($fromCode, $toCode);
        }

        $base = BigDecimal::of((string) $value)
            ->multipliedBy($this->factor($from, $organizationId, $farmId))
            ->plus($from->to_base_offset);

        $result = $base->minus($to->to_base_offset)
            ->dividedBy($this->factor($to, $organizationId, $farmId), self::INTERNAL_SCALE, RoundingMode::HalfUp)
            ->toScale(self::SCALE, RoundingMode::HalfUp)
            ->strippedOfTrailingZeros();

        return (string) $result;
    }

    public function unit(string $code, ?string $organizationId = null): Unit
    {
        $units = $this->units[$organizationId ?? ''] ??= Unit::query()
            ->whereNull('organization_id')
            ->when($organizationId, fn ($q) => $q->orWhere('organization_id', $organizationId))
            ->orderByRaw('organization_id IS NULL') // organization units override global ones
            ->get()
            ->unique('code')
            ->keyBy('code');

        return $units->get($code) ?? throw UnitConversionException::unknownUnit($code);
    }

    /** Size of one unit in the base unit, for this organization / farm. */
    public function factor(Unit $unit, ?string $organizationId = null, ?string $farmId = null): string
    {
        if (! $unit->is_adjustable || $organizationId === null) {
            return $unit->to_base_factor;
        }

        return $this->factors[$unit->id.'|'.$organizationId.'|'.$farmId] ??= UnitOverride::query()
            ->withoutGlobalScopes()
            ->where('unit_id', $unit->id)
            ->where('organization_id', $organizationId)
            ->where(fn ($q) => $q->whereNull('farm_id')->when($farmId, fn ($q) => $q->orWhere('farm_id', $farmId)))
            ->orderByRaw('farm_id IS NULL') // farm value first
            ->value('to_base_factor') ?? $unit->to_base_factor;
    }

    public function flush(): void
    {
        $this->units = [];
        $this->factors = [];
    }
}

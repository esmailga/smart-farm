<?php

namespace App\Domains\Farms\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/**
 * Kinds of area on the farm map. The hierarchy is free (any type can hold any
 * other), so every farm layout fits.
 */
enum LandUnitType: string implements HasLabel
{
    use TranslatableEnum;

    case Field = 'field';
    case Block = 'block';
    case Section = 'section';
    case Greenhouse = 'greenhouse';
    case Row = 'row';
    case Bed = 'bed';
    case Pond = 'pond';
    case Building = 'building';
    case Other = 'other';

    public static function translationKey(): string
    {
        return 'enums.land_unit_type';
    }

    /** Rows are usually drawn as a line; everything else as an area. */
    public function defaultShape(): string
    {
        return $this === self::Row ? 'LineString' : 'Polygon';
    }

    /**
     * Suggested type for an area drawn inside one of this type, following the usual
     * farm levels: field > block > section > bed. Null: no suggestion (uses Field).
     */
    public function childDefault(): ?self
    {
        return match ($this) {
            self::Field => self::Block,
            self::Block => self::Section,
            self::Section, self::Greenhouse => self::Bed,
            default => null,
        };
    }

    /** Suggested type for a new area inside $parent (or directly on the farm). */
    public static function defaultFor(?self $parent): self
    {
        return $parent?->childDefault() ?? self::Field;
    }

    public function defaultColor(): string
    {
        return match ($this) {
            self::Field => '#65a30d',
            self::Block => '#16a34a',
            self::Section => '#0d9488',
            self::Greenhouse => '#0891b2',
            self::Row => '#a16207',
            self::Bed => '#ca8a04',
            self::Pond => '#2563eb',
            self::Building => '#57534e',
            self::Other => '#7c3aed',
        };
    }
}

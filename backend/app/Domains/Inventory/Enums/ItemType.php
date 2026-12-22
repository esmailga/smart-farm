<?php

namespace App\Domains\Inventory\Enums;

use App\Domains\Reference\Enums\Dimension;
use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum ItemType: string implements HasColor, HasLabel
{
    use TranslatableEnum;

    case Fertilizer = 'fertilizer';
    case Pesticide = 'pesticide';
    case SeedSeedling = 'seed_seedling';
    case PackingMaterial = 'packing_material';
    case Fuel = 'fuel';
    case Tool = 'tool';
    case HarvestedCrop = 'harvested_crop';
    case Other = 'other';

    public static function translationKey(): string
    {
        return 'enums.item_type';
    }

    /** Products that are applied to plants (fertilization, treatments). */
    public function isAgrochemical(): bool
    {
        return in_array($this, [self::Fertilizer, self::Pesticide], true);
    }

    public function defaultDimension(): Dimension
    {
        return match ($this) {
            self::Fuel => Dimension::Volume,
            self::PackingMaterial, self::Tool, self::SeedSeedling => Dimension::Count,
            default => Dimension::Mass,
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Fertilizer => 'area_fertilizer',
            self::Pesticide => 'area_health',
            self::SeedSeedling => 'area_crops',
            self::PackingMaterial => 'area_stock',
            self::Fuel, self::Tool => 'area_equipment',
            self::HarvestedCrop => 'area_harvest',
            self::Other => 'gray',
        };
    }
}

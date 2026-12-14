<?php

namespace App\Domains\Irrigation\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

enum IrrigationAssetType: string implements HasLabel
{
    use TranslatableEnum;

    case Well = 'well';
    case Pump = 'pump';
    case Tank = 'tank';
    case Valve = 'valve';
    case Pipe = 'pipe';

    public static function translationKey(): string
    {
        return 'enums.irrigation_asset_type';
    }

    /** Pipes are drawn as lines; everything else is a point. */
    public function shape(): string
    {
        return $this === self::Pipe ? 'LineString' : 'Point';
    }

    public function color(): string
    {
        return match ($this) {
            self::Well => '#1d4ed8',
            self::Pump => '#7c3aed',
            self::Tank => '#0891b2',
            self::Valve => '#ea580c',
            self::Pipe => '#0284c7',
        };
    }

    /** Detail fields that apply to this type. @return list<string> */
    public function fields(): array
    {
        return match ($this) {
            self::Well => ['depth_m', 'flow_rate_m3h'],
            self::Pump => ['flow_rate_m3h', 'equipment_id'],
            self::Tank => ['capacity_m3'],
            self::Valve => ['land_unit_ids'],
            self::Pipe => ['diameter_mm'],
        };
    }
}

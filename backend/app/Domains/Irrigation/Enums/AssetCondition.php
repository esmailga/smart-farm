<?php

namespace App\Domains\Irrigation\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

enum AssetCondition: string implements HasLabel
{
    use TranslatableEnum;

    case Working = 'working';
    case NeedsRepair = 'needs_repair';
    case OutOfService = 'out_of_service';

    public static function translationKey(): string
    {
        return 'enums.asset_condition';
    }

    public function color(): string
    {
        return match ($this) {
            self::Working => '#16a34a',
            self::NeedsRepair => '#d97706',
            self::OutOfService => '#dc2626',
        };
    }
}

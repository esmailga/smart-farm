<?php

namespace App\Domains\Analysis\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** What was tested. */
enum AnalysisKind: string implements HasColor, HasLabel
{
    use TranslatableEnum;

    case Soil = 'soil';
    case Water = 'water';
    case Leaf = 'leaf';

    public static function translationKey(): string
    {
        return 'enums.analysis_kind';
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Soil => 'warning',
            self::Water => 'info',
            self::Leaf => 'success',
        };
    }
}

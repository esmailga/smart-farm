<?php

namespace App\Domains\Catalogue\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

enum CropLifecycle: string implements HasLabel
{
    use TranslatableEnum;

    case Perennial = 'perennial';
    case Annual = 'annual';

    public static function translationKey(): string
    {
        return 'enums.crop_lifecycle';
    }
}

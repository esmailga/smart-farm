<?php

namespace App\Domains\Billing\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

enum FeatureType: string implements HasLabel
{
    use TranslatableEnum;

    case Boolean = 'boolean';
    case Limit = 'limit';

    public static function translationKey(): string
    {
        return 'enums.feature_type';
    }
}

<?php

namespace App\Domains\Blueprints\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** What a blueprint's fertilizer dose is for; a client's amounts are worked out from it. */
enum DoseBasis: string implements HasLabel
{
    use TranslatableEnum;

    case PerTree = 'per_tree';
    case PerHectare = 'per_hectare';

    public static function translationKey(): string
    {
        return 'enums.dose_basis';
    }
}

<?php

namespace App\Domains\Access\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** Where an added farm permission applies. */
enum PermissionScope: string implements HasLabel
{
    use TranslatableEnum;

    case AssignedFarms = 'assigned_farms';
    case AllFarms = 'all_farms';

    public static function translationKey(): string
    {
        return 'enums.permission_scope';
    }
}

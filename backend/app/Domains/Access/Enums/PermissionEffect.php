<?php

namespace App\Domains\Access\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** A change the owner made to one member's permissions, on top of the member's role. */
enum PermissionEffect: string implements HasLabel
{
    use TranslatableEnum;

    case Added = 'added';
    case Removed = 'removed';

    public static function translationKey(): string
    {
        return 'enums.permission_effect';
    }
}

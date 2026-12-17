<?php

namespace App\Domains\Farms\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** Place of a stem in its mat, oldest first: the mother bears the next bunch. */
enum StemRole: string implements HasLabel
{
    use TranslatableEnum;

    case Mother = 'mother';
    case Daughter = 'daughter';
    case Granddaughter = 'granddaughter';
    case Follower = 'follower';

    public static function translationKey(): string
    {
        return 'enums.stem_role';
    }

    /** 0 for the mother, 1 for the daughter... */
    public function rank(): int
    {
        return (int) array_search($this, self::cases(), true);
    }
}

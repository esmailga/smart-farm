<?php

namespace App\Domains\Harvest\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** How a fruit count was made: every fruit, a sample of plants scaled up, or a quick estimate. */
enum CountMethod: string implements HasLabel
{
    use TranslatableEnum;

    case Full = 'full';
    case Sampled = 'sampled';
    case Estimated = 'estimated';

    public static function translationKey(): string
    {
        return 'enums.count_method';
    }
}

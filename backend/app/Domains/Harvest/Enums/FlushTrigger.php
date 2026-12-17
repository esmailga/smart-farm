<?php

namespace App\Domains\Harvest\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** What brought on the flush of new shoots before a leaf-crop cut (qat): rain, irrigation or bought water. */
enum FlushTrigger: string implements HasLabel
{
    use TranslatableEnum;

    case Rain = 'rain';
    case Irrigation = 'irrigation';
    case Tanker = 'tanker';
    case Other = 'other';

    public static function translationKey(): string
    {
        return 'enums.flush_trigger';
    }
}

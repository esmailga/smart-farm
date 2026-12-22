<?php

namespace App\Domains\Analysis\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum SuggestionStatus: string implements HasColor, HasLabel
{
    use TranslatableEnum;

    case Pending = 'pending';
    case Accepted = 'accepted';
    case Left = 'left';

    public static function translationKey(): string
    {
        return 'enums.suggestion_status';
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Accepted => 'success',
            self::Left => 'gray',
        };
    }
}

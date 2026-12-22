<?php

namespace App\Domains\Catalogue\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

enum HarvestPart: string implements HasLabel
{
    use TranslatableEnum;

    case Fruit = 'fruit';
    case Leaf = 'leaf';
    case Tuber = 'tuber';
    case Bulb = 'bulb';
    case Root = 'root';
    case Other = 'other';

    public static function translationKey(): string
    {
        return 'enums.harvest_part';
    }
}

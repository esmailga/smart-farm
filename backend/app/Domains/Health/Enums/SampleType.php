<?php

namespace App\Domains\Health\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** What was sent to the lab. */
enum SampleType: string implements HasLabel
{
    use TranslatableEnum;

    case Leaf = 'leaf';
    case Fruit = 'fruit';
    case Stem = 'stem';
    case Root = 'root';
    case Soil = 'soil';
    case Water = 'water';
    case Insect = 'insect';
    case Other = 'other';

    public static function translationKey(): string
    {
        return 'enums.sample_type';
    }
}

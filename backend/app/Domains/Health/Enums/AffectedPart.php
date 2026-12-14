<?php

namespace App\Domains\Health\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** Part of the plant where a symptom shows. */
enum AffectedPart: string implements HasLabel
{
    use TranslatableEnum;

    case Leaf = 'leaf';
    case Shoot = 'shoot';
    case Flower = 'flower';
    case Fruit = 'fruit';
    case Stem = 'stem';
    case Trunk = 'trunk';
    case Root = 'root';
    case WholePlant = 'whole_plant';

    public static function translationKey(): string
    {
        return 'enums.affected_part';
    }
}

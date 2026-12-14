<?php

namespace App\Domains\Catalogue\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

enum CropCategory: string implements HasLabel
{
    use TranslatableEnum;

    case Fruit = 'fruit';
    case Vegetable = 'vegetable';
    case CashCrop = 'cash_crop';
    case FieldCrop = 'field_crop';
    case Other = 'other';

    public static function translationKey(): string
    {
        return 'enums.crop_category';
    }
}

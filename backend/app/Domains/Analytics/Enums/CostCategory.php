<?php

namespace App\Domains\Analytics\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** What money was spent on. The last three only come from records made elsewhere. */
enum CostCategory: string implements HasLabel
{
    use TranslatableEnum;

    case Labour = 'labour';
    case Water = 'water';
    case Fuel = 'fuel';
    case Electricity = 'electricity';
    case Rent = 'rent';
    case Transport = 'transport';
    case Machinery = 'machinery';
    case Packing = 'packing';
    case Seeds = 'seeds';
    case Other = 'other';
    case Fertilizer = 'fertilizer';
    case Treatment = 'treatment';
    case Supplies = 'supplies';

    public static function translationKey(): string
    {
        return 'enums.cost_category';
    }

    /** @return array<string, string> what a person can enter */
    public static function manual(): array
    {
        return collect(self::cases())->reject(fn (self $c) => in_array($c, [self::Fertilizer, self::Treatment, self::Supplies], true))
            ->mapWithKeys(fn (self $c) => [$c->value => $c->getLabel()])->all();
    }
}

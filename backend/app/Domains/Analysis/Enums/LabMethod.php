<?php

namespace App\Domains\Analysis\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** How the lab measured it. Numbers from different methods can't be compared with each other. */
enum LabMethod: string implements HasLabel
{
    use TranslatableEnum;

    // Phosphorus and other nutrients
    case Olsen = 'olsen';
    case Bray = 'bray';
    case Mehlich3 = 'mehlich_3';
    case AmmoniumAcetate = 'ammonium_acetate';
    case Dtpa = 'dtpa';
    // Salinity and pH: how much water the soil is mixed with
    case SaturatedPaste = 'saturated_paste';
    case OneToOne = 'one_to_one';
    case OneToTwoAndHalf = 'one_to_two_and_half';
    case OneToFive = 'one_to_five';

    public static function translationKey(): string
    {
        return 'enums.lab_method';
    }
}

<?php

namespace App\Domains\Health\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** Chemical, biological or cultural (farming practice) treatment. */
enum TreatmentKind: string implements HasLabel
{
    use TranslatableEnum;

    case Chemical = 'chemical';
    case Biological = 'biological';
    case Cultural = 'cultural';

    public static function translationKey(): string
    {
        return 'enums.treatment_kind';
    }
}

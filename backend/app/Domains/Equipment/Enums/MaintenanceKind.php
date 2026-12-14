<?php

namespace App\Domains\Equipment\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

enum MaintenanceKind: string implements HasLabel
{
    use TranslatableEnum;

    case Service = 'service';
    case Repair = 'repair';
    case Inspection = 'inspection';

    public static function translationKey(): string
    {
        return 'enums.maintenance_kind';
    }
}

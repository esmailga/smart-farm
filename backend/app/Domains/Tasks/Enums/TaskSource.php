<?php

namespace App\Domains\Tasks\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** How a task was created. */
enum TaskSource: string implements HasLabel
{
    use TranslatableEnum;

    case Manual = 'manual';
    case Worker = 'worker';
    case FertilizationPlan = 'fertilization_plan';
    case EquipmentService = 'equipment_service';
    case Prescription = 'prescription';
    case HarvestPlan = 'harvest_plan';
    case IrrigationPlan = 'irrigation_plan';
    case LabTest = 'lab_test';

    public static function translationKey(): string
    {
        return 'enums.task_source';
    }
}

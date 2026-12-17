<?php

namespace App\Domains\Access\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

enum Permission: string implements HasLabel
{
    use TranslatableEnum;

    case FarmsView = 'farms.view';
    case FarmsManage = 'farms.manage';
    case SeasonsManage = 'seasons.manage';
    case MembersView = 'members.view';
    case MembersManage = 'members.manage';
    case BillingManage = 'billing.manage';
    case ReportsView = 'reports.view';
    case ReportsExport = 'reports.export';
    case TasksManage = 'tasks.manage';
    case TasksExecute = 'tasks.execute';
    case HealthCasesReport = 'health_cases.report';
    case HealthCasesView = 'health_cases.view';
    case HealthCasesManage = 'health_cases.manage';
    case PrescriptionsSign = 'prescriptions.sign';
    case ActivityView = 'activity.view';
    case UnitsManage = 'units.manage';
    case CatalogueManage = 'catalogue.manage';
    case InventoryView = 'inventory.view';
    case InventoryManage = 'inventory.manage';
    case HarvestsRecord = 'harvests.record';
    case HarvestsOverridePhi = 'harvests.override_phi';
    case HarvestsPlan = 'harvests.plan';
    case HarvestsCorrect = 'harvests.correct';
    case FruitRecord = 'fruit.record';
    case EquipmentView = 'equipment.view';
    case EquipmentManage = 'equipment.manage';
    case EquipmentLog = 'equipment.log';
    case StagesRecord = 'stages.record';
    case FertilizationManage = 'fertilization.manage';
    case FertilizationApprove = 'fertilization.approve';
    case FertilizationApply = 'fertilization.apply';
    case IrrigationManage = 'irrigation.manage';
    case IrrigationRecord = 'irrigation.record';
    case KnowledgeBaseManage = 'knowledge_base.manage';
    case SymptomCheckerUse = 'symptom_checker.use';

    public static function translationKey(): string
    {
        return 'enums.permission';
    }
}

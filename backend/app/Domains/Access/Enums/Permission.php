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

    // The organization panel itself; each of its pages also asks for its own permission.
    case OrganizationPanelOpen = 'organization_panel.open';

    // One "view" per module, so a module can be switched on or off for one member.
    case MapView = 'map.view';
    case TasksView = 'tasks.view';
    case HarvestsView = 'harvests.view';
    case FruitView = 'fruit.view';
    case FertilizationView = 'fertilization.view';
    case IrrigationView = 'irrigation.view';
    case WeatherView = 'weather.view';
    case ImageryView = 'imagery.view';
    case StagesView = 'stages.view';
    case CatalogueView = 'catalogue.view';

    // Selling and stock transactions.
    case PurchasesRecord = 'purchases.record';
    case SalesRecord = 'sales.record';
    case SalesViewPrices = 'sales.view_prices';
    case StockAdjust = 'stock.adjust';

    // Asking the platform for a vetted doctor or engineer, and requesting on-site visits.
    case RequestDoctor = 'professionals.request_doctor';
    case RequestEngineer = 'professionals.request_engineer';
    case RequestDoctorVisit = 'professionals.request_doctor_visit';
    case RequestEngineerVisit = 'professionals.request_engineer_visit';
    // Soil, water and leaf tests.
    case LabTestsView = 'lab_tests.view';
    case LabTestsCollect = 'lab_tests.collect';
    case LabTestsManage = 'lab_tests.manage';
    case LabTestsReview = 'lab_tests.review';

    // Costs, cost per kg and profit.
    case CostsView = 'costs.view';
    case CostsManage = 'costs.manage';

    public static function translationKey(): string
    {
        return 'enums.permission';
    }

    /** Only the owner holds these; they can't be added to anyone else. */
    public function isOwnerOnly(): bool
    {
        return in_array($this, [self::MembersManage, self::BillingManage], true);
    }

    /**
     * Permissions used on one farm at a time. When the owner adds one to a member they choose
     * whether it applies on the member's assigned farms or on every farm of the organization.
     * The others work across the whole organization.
     */
    public function isFarmScoped(): bool
    {
        return in_array($this, [
            self::FarmsView, self::FarmsManage, self::MapView,
            self::TasksView, self::TasksManage, self::TasksExecute,
            self::HealthCasesReport, self::HealthCasesView, self::HealthCasesManage, self::PrescriptionsSign,
            self::HarvestsView, self::HarvestsRecord, self::HarvestsOverridePhi, self::HarvestsPlan, self::HarvestsCorrect,
            self::FruitView, self::FruitRecord, self::EquipmentLog, self::StagesView, self::StagesRecord,
            self::FertilizationView, self::FertilizationManage, self::FertilizationApprove, self::FertilizationApply,
            self::IrrigationView, self::IrrigationManage, self::IrrigationRecord,
            self::WeatherView, self::ImageryView, self::SalesRecord,
            self::LabTestsView, self::LabTestsCollect, self::LabTestsManage, self::LabTestsReview,
            self::CostsView, self::CostsManage,
            self::RequestDoctorVisit, self::RequestEngineerVisit,
        ], true);
    }

    /**
     * The groups shown on the owner's permissions screen, in order.
     *
     * @return array<string, list<self>>
     */
    public static function groups(): array
    {
        return [
            'organization' => [self::OrganizationPanelOpen],
            'farms' => [self::FarmsView, self::FarmsManage, self::SeasonsManage, self::MapView, self::UnitsManage],
            'tasks' => [self::TasksView, self::TasksManage, self::TasksExecute],
            'health' => [self::HealthCasesView, self::HealthCasesReport, self::HealthCasesManage, self::PrescriptionsSign, self::SymptomCheckerUse, self::KnowledgeBaseManage],
            'harvest' => [self::HarvestsView, self::HarvestsRecord, self::HarvestsPlan, self::HarvestsCorrect, self::HarvestsOverridePhi, self::FruitView, self::FruitRecord],
            'crop_care' => [self::StagesView, self::StagesRecord, self::FertilizationView, self::FertilizationManage, self::FertilizationApprove, self::FertilizationApply, self::IrrigationView, self::IrrigationManage, self::IrrigationRecord],
            'lab_tests' => [self::LabTestsView, self::LabTestsCollect, self::LabTestsManage, self::LabTestsReview],
            'environment' => [self::WeatherView, self::ImageryView],
            'stock' => [self::InventoryView, self::InventoryManage, self::PurchasesRecord, self::SalesRecord, self::SalesViewPrices, self::StockAdjust, self::CatalogueView, self::CatalogueManage],
            'equipment' => [self::EquipmentView, self::EquipmentManage, self::EquipmentLog],
            'professionals' => [self::RequestDoctor, self::RequestEngineer, self::RequestDoctorVisit, self::RequestEngineerVisit],
            'reports' => [self::ReportsView, self::ReportsExport, self::CostsView, self::CostsManage, self::ActivityView, self::MembersView],
        ];
    }
}

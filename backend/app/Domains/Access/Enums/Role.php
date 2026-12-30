<?php

namespace App\Domains\Access\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/**
 * Organization-level roles. Role definitions are global (shared by every
 * organization); assignments are per organization (spatie/permission teams).
 * Platform administrators are flagged on the user (users.is_platform_admin).
 */
enum Role: string implements HasLabel
{
    use TranslatableEnum;

    case OrgOwner = 'org_owner';
    case FarmManager = 'farm_manager';
    case AgriDoctor = 'agri_doctor';
    case AgriEngineer = 'agri_engineer';
    case Supervisor = 'supervisor';
    case Worker = 'worker';
    case Viewer = 'viewer';

    public static function translationKey(): string
    {
        return 'enums.role';
    }

    /**
     * Default permissions of the role. Every role can open the modules it could open before
     * they had their own "view" permission (they all rode on farms.view).
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        if ($this === self::OrgOwner) {
            return Permission::cases();
        }

        $panel = $this === self::Worker ? [] : [Permission::OrganizationPanelOpen];

        return [...$panel, ...$this->ownPermissions(), ...self::moduleViews()];
    }

    /** @return list<Permission> */
    public static function moduleViews(): array
    {
        return [
            Permission::MapView, Permission::TasksView, Permission::HarvestsView, Permission::FruitView,
            Permission::FertilizationView, Permission::IrrigationView, Permission::WeatherView,
            Permission::ImageryView, Permission::StagesView, Permission::CatalogueView,
        ];
    }

    /** @return list<Permission> */
    private function ownPermissions(): array
    {
        return match ($this) {
            self::OrgOwner => Permission::cases(),
            self::FarmManager => [
                Permission::FarmsView, Permission::FarmsManage, Permission::SeasonsManage,
                Permission::MembersView, Permission::ReportsView, Permission::ReportsExport,
                Permission::TasksManage, Permission::HealthCasesReport, Permission::HealthCasesView, Permission::ActivityView,
                Permission::UnitsManage, Permission::CatalogueManage,
                Permission::InventoryView, Permission::InventoryManage, Permission::HarvestsRecord,
                Permission::PurchasesRecord, Permission::SalesRecord, Permission::SalesViewPrices, Permission::StockAdjust,
                Permission::RequestDoctor, Permission::RequestEngineer,
                Permission::RequestDoctorVisit, Permission::RequestEngineerVisit,
                Permission::HarvestsPlan, Permission::HarvestsCorrect, Permission::FruitRecord,
                Permission::EquipmentView, Permission::EquipmentManage, Permission::EquipmentLog,
                Permission::StagesRecord, Permission::FertilizationManage, Permission::FertilizationApply,
                Permission::IrrigationManage, Permission::IrrigationRecord,
                Permission::KnowledgeBaseManage, Permission::SymptomCheckerUse,
                Permission::LabTestsView, Permission::LabTestsCollect, Permission::LabTestsManage,
                Permission::CostsView, Permission::CostsManage,
            ],
            self::AgriDoctor => [
                Permission::FarmsView, Permission::ReportsView, Permission::HealthCasesReport, Permission::HealthCasesView,
                Permission::HealthCasesManage, Permission::PrescriptionsSign, Permission::TasksManage,
                Permission::InventoryView, Permission::EquipmentView, Permission::StagesRecord,
                Permission::FertilizationManage, Permission::FertilizationApprove, Permission::FertilizationApply,
                Permission::IrrigationManage, Permission::IrrigationRecord,
                Permission::KnowledgeBaseManage, Permission::SymptomCheckerUse,
                Permission::LabTestsView, Permission::LabTestsCollect, Permission::LabTestsManage, Permission::LabTestsReview,
            ],
            self::AgriEngineer => [
                Permission::FarmsView, Permission::ReportsView, Permission::HealthCasesReport, Permission::HealthCasesView, Permission::TasksManage,
                Permission::InventoryView, Permission::EquipmentView, Permission::StagesRecord,
                Permission::FertilizationManage, Permission::FertilizationApprove, Permission::FertilizationApply,
                Permission::IrrigationManage, Permission::IrrigationRecord,
                Permission::KnowledgeBaseManage, Permission::SymptomCheckerUse,
                Permission::LabTestsView, Permission::LabTestsCollect, Permission::LabTestsManage, Permission::LabTestsReview,
            ],
            self::Supervisor => [
                Permission::FarmsView, Permission::ReportsView, Permission::TasksManage,
                Permission::TasksExecute, Permission::HealthCasesReport, Permission::HealthCasesView,
                Permission::InventoryView, Permission::HarvestsRecord, Permission::HarvestsPlan, Permission::FruitRecord,
                Permission::EquipmentView, Permission::EquipmentLog, Permission::StagesRecord, Permission::FertilizationApply, Permission::IrrigationRecord,
                Permission::LabTestsView, Permission::LabTestsCollect,
            ],
            self::Worker => [
                Permission::FarmsView, Permission::TasksExecute, Permission::HarvestsRecord, Permission::FruitRecord, Permission::HealthCasesReport,
                Permission::EquipmentView, Permission::EquipmentLog, Permission::StagesRecord, Permission::FertilizationApply, Permission::IrrigationRecord,
                Permission::LabTestsCollect,
            ],
            self::Viewer => [
                Permission::FarmsView, Permission::ReportsView, Permission::HealthCasesView,
                Permission::InventoryView, Permission::EquipmentView,
                Permission::LabTestsView,
            ],
        };
    }
}

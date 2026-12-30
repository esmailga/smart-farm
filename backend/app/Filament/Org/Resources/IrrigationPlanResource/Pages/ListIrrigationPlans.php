<?php

namespace App\Filament\Org\Resources\IrrigationPlanResource\Pages;

use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Professionals\Enums\EngineerNeed;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Filament\Concerns\BlueprintSchema;
use App\Filament\Org\Actions\RequestOnSiteVisitAction;
use App\Filament\Org\Resources\IrrigationPlanResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListIrrigationPlans extends ListRecords
{
    protected static string $resource = IrrigationPlanResource::class;

    protected function getHeaderActions(): array
    {
        return [
            RequestOnSiteVisitAction::make(ProfessionalType::Engineer, defaultNeed: EngineerNeed::Irrigation),
            IrrigationPlanResource::taskSettingsAction(),
            BlueprintSchema::startAction(BlueprintKind::Irrigation, IrrigationPlanResource::class, fn () => IrrigationPlanResource::manageableFarms()),
            CreateAction::make(),
        ];
    }
}

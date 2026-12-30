<?php

namespace App\Filament\Org\Resources\FertilizationPlanResource\Pages;

use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Professionals\Enums\EngineerNeed;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Filament\Concerns\BlueprintSchema;
use App\Filament\Org\Actions\RequestOnSiteVisitAction;
use App\Filament\Org\Resources\FertilizationPlanResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListFertilizationPlans extends ListRecords
{
    protected static string $resource = FertilizationPlanResource::class;

    protected function getHeaderActions(): array
    {
        return [
            RequestOnSiteVisitAction::make(ProfessionalType::Engineer, defaultNeed: EngineerNeed::Fertilization),
            BlueprintSchema::startAction(BlueprintKind::Fertilization, FertilizationPlanResource::class, fn () => FertilizationPlanResource::manageableFarms()),
            CreateAction::make(),
        ];
    }
}

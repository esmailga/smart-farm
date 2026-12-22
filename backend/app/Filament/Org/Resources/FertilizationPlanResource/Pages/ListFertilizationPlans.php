<?php

namespace App\Filament\Org\Resources\FertilizationPlanResource\Pages;

use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Filament\Concerns\BlueprintSchema;
use App\Filament\Org\Resources\FertilizationPlanResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListFertilizationPlans extends ListRecords
{
    protected static string $resource = FertilizationPlanResource::class;

    protected function getHeaderActions(): array
    {
        return [BlueprintSchema::startAction(BlueprintKind::Fertilization, FertilizationPlanResource::class, fn () => FertilizationPlanResource::manageableFarms()), CreateAction::make()];
    }
}

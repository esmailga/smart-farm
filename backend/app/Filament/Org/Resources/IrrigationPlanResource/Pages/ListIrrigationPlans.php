<?php

namespace App\Filament\Org\Resources\IrrigationPlanResource\Pages;

use App\Filament\Org\Resources\IrrigationPlanResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListIrrigationPlans extends ListRecords
{
    protected static string $resource = IrrigationPlanResource::class;

    protected function getHeaderActions(): array
    {
        return [IrrigationPlanResource::taskSettingsAction(), CreateAction::make()];
    }
}

<?php

namespace App\Filament\Admin\Resources\IrrigationBlueprintResource\Pages;

use App\Filament\Admin\Resources\IrrigationBlueprintResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListIrrigationBlueprints extends ListRecords
{
    protected static string $resource = IrrigationBlueprintResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}

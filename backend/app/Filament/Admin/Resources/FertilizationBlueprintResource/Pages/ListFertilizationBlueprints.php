<?php

namespace App\Filament\Admin\Resources\FertilizationBlueprintResource\Pages;

use App\Filament\Admin\Resources\FertilizationBlueprintResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListFertilizationBlueprints extends ListRecords
{
    protected static string $resource = FertilizationBlueprintResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}

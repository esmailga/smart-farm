<?php

namespace App\Filament\Org\Resources\FarmCostResource\Pages;

use App\Filament\Org\Resources\FarmCostResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListFarmCosts extends ListRecords
{
    protected static string $resource = FarmCostResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}

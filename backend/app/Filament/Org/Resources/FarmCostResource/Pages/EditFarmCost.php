<?php

namespace App\Filament\Org\Resources\FarmCostResource\Pages;

use App\Filament\Org\Resources\FarmCostResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditFarmCost extends EditRecord
{
    protected static string $resource = FarmCostResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }
}

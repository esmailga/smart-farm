<?php

namespace App\Filament\Org\Resources\EquipmentTypeResource\Pages;

use App\Filament\Org\Resources\EquipmentTypeResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListEquipmentTypes extends ListRecords
{
    protected static string $resource = EquipmentTypeResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}

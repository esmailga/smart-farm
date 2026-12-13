<?php

namespace App\Filament\Admin\Resources\UnitOverrideResource\Pages;

use App\Filament\Admin\Resources\UnitOverrideResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListUnitOverrides extends ListRecords
{
    protected static string $resource = UnitOverrideResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}

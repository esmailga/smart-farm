<?php

namespace App\Filament\Org\Resources\FarmResource\Pages;

use App\Filament\Org\Resources\FarmResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListFarms extends ListRecords
{
    protected static string $resource = FarmResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}

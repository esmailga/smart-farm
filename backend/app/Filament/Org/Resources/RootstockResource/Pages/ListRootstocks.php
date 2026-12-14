<?php

namespace App\Filament\Org\Resources\RootstockResource\Pages;

use App\Filament\Org\Resources\RootstockResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListRootstocks extends ListRecords
{
    protected static string $resource = RootstockResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}

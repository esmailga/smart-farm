<?php

namespace App\Filament\Org\Resources\SeasonResource\Pages;

use App\Filament\Org\Resources\SeasonResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListSeasons extends ListRecords
{
    protected static string $resource = SeasonResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}

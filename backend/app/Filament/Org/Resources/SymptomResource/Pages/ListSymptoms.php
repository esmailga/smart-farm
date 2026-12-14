<?php

namespace App\Filament\Org\Resources\SymptomResource\Pages;

use App\Filament\Org\Resources\SymptomResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListSymptoms extends ListRecords
{
    protected static string $resource = SymptomResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}

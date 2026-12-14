<?php

namespace App\Filament\Org\Resources\CropVarietyResource\Pages;

use App\Filament\Org\Resources\CropVarietyResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCropVarieties extends ListRecords
{
    protected static string $resource = CropVarietyResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}

<?php

namespace App\Filament\Admin\Resources\CropResource\Pages;

use App\Filament\Admin\Resources\CropResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCrops extends ListRecords
{
    protected static string $resource = CropResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}

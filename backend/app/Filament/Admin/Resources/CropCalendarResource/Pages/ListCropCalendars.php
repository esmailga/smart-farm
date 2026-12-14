<?php

namespace App\Filament\Admin\Resources\CropCalendarResource\Pages;

use App\Filament\Admin\Resources\CropCalendarResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCropCalendars extends ListRecords
{
    protected static string $resource = CropCalendarResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}

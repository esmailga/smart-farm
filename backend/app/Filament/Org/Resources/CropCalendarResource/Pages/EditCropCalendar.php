<?php

namespace App\Filament\Org\Resources\CropCalendarResource\Pages;

use App\Filament\Org\Resources\CropCalendarResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditCropCalendar extends EditRecord
{
    protected static string $resource = CropCalendarResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}

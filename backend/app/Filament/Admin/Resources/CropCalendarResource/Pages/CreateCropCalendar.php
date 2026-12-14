<?php

namespace App\Filament\Admin\Resources\CropCalendarResource\Pages;

use App\Filament\Admin\Resources\CropCalendarResource;
use Filament\Resources\Pages\CreateRecord;

class CreateCropCalendar extends CreateRecord
{
    protected static string $resource = CropCalendarResource::class;

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}

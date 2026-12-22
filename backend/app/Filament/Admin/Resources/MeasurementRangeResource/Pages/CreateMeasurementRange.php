<?php

namespace App\Filament\Admin\Resources\MeasurementRangeResource\Pages;

use App\Filament\Admin\Resources\MeasurementRangeResource;
use Filament\Resources\Pages\CreateRecord;

class CreateMeasurementRange extends CreateRecord
{
    protected static string $resource = MeasurementRangeResource::class;

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}

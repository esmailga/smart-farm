<?php

namespace App\Filament\Org\Resources\EquipmentTypeResource\Pages;

use App\Filament\Org\Resources\EquipmentTypeResource;
use Filament\Resources\Pages\CreateRecord;

class CreateEquipmentType extends CreateRecord
{
    protected static string $resource = EquipmentTypeResource::class;

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}

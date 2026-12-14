<?php

namespace App\Filament\Org\Resources\EquipmentTypeResource\Pages;

use App\Filament\Org\Resources\EquipmentTypeResource;
use Filament\Resources\Pages\EditRecord;

class EditEquipmentType extends EditRecord
{
    protected static string $resource = EquipmentTypeResource::class;

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}

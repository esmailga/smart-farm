<?php

namespace App\Filament\Org\Resources\EquipmentResource\Pages;

use App\Domains\Equipment\Services\ServiceReminders;
use App\Filament\Org\Resources\EquipmentResource;
use Filament\Resources\Pages\CreateRecord;

class CreateEquipment extends CreateRecord
{
    protected static string $resource = EquipmentResource::class;

    protected function afterCreate(): void
    {
        app(ServiceReminders::class)->check($this->record);
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}

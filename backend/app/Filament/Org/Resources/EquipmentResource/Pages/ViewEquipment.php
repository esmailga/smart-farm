<?php

namespace App\Filament\Org\Resources\EquipmentResource\Pages;

use App\Filament\Org\Resources\EquipmentResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewEquipment extends ViewRecord
{
    protected static string $resource = EquipmentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EquipmentResource::recordHoursAction()->after(fn () => $this->refreshFormData(['current_hours'])),
            EquipmentResource::logMaintenanceAction()->after(fn () => $this->dispatch('$refresh')),
            EditAction::make(),
        ];
    }
}

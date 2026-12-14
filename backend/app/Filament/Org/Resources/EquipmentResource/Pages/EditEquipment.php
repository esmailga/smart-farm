<?php

namespace App\Filament\Org\Resources\EquipmentResource\Pages;

use App\Domains\Equipment\Models\Equipment;
use App\Domains\Equipment\Services\ServiceReminders;
use App\Filament\Org\Resources\EquipmentResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditEquipment extends EditRecord
{
    protected static string $resource = EquipmentResource::class;

    protected function getHeaderActions(): array
    {
        return [ViewAction::make(), DeleteAction::make()];
    }

    /** A new interval or last service point starts a new reminder cycle. */
    protected function afterSave(): void
    {
        /** @var Equipment $equipment */
        $equipment = $this->record;
        if ($equipment->wasChanged(['service_interval_hours', 'last_service_hours', 'tracks_hours'])) {
            $equipment->forceFill(['reminded_for_hours' => null])->saveQuietly();
        }
        app(ServiceReminders::class)->check($equipment);
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}

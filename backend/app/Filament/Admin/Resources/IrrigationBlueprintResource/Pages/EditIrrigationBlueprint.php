<?php

namespace App\Filament\Admin\Resources\IrrigationBlueprintResource\Pages;

use App\Filament\Admin\Resources\IrrigationBlueprintResource;
use App\Filament\Concerns\AnnouncesBlueprint;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditIrrigationBlueprint extends EditRecord
{
    use AnnouncesBlueprint;

    protected static string $resource = IrrigationBlueprintResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()->modalDescription(__('messages.blueprint_delete'))];
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}

<?php

namespace App\Filament\Admin\Resources\FertilizationBlueprintResource\Pages;

use App\Filament\Admin\Resources\FertilizationBlueprintResource;
use App\Filament\Concerns\AnnouncesBlueprint;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditFertilizationBlueprint extends EditRecord
{
    use AnnouncesBlueprint;

    protected static string $resource = FertilizationBlueprintResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()->modalDescription(__('messages.blueprint_delete'))];
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}

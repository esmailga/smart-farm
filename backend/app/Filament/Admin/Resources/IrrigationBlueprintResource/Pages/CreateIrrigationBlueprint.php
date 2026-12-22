<?php

namespace App\Filament\Admin\Resources\IrrigationBlueprintResource\Pages;

use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Filament\Admin\Resources\IrrigationBlueprintResource;
use Filament\Resources\Pages\CreateRecord;

class CreateIrrigationBlueprint extends CreateRecord
{
    protected static string $resource = IrrigationBlueprintResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return [...$data, 'kind' => BlueprintKind::Irrigation];
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}

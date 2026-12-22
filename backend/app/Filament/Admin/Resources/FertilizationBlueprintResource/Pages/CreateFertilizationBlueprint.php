<?php

namespace App\Filament\Admin\Resources\FertilizationBlueprintResource\Pages;

use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Filament\Admin\Resources\FertilizationBlueprintResource;
use Filament\Resources\Pages\CreateRecord;

class CreateFertilizationBlueprint extends CreateRecord
{
    protected static string $resource = FertilizationBlueprintResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return [...$data, 'kind' => BlueprintKind::Fertilization];
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}

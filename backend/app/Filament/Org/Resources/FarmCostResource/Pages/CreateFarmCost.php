<?php

namespace App\Filament\Org\Resources\FarmCostResource\Pages;

use App\Filament\Org\Resources\FarmCostResource;
use Filament\Resources\Pages\CreateRecord;

class CreateFarmCost extends CreateRecord
{
    protected static string $resource = FarmCostResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['organization_id'] = tenant()->getTenantKey();
        $data['currency'] = tenant()?->currency ?? 'YER';
        $data['created_by'] = auth()->id();

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}

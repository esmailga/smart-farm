<?php

namespace App\Filament\Org\Resources\FertilizationPlanResource\Pages;

use App\Filament\Org\Resources\FertilizationPlanResource;
use Filament\Resources\Pages\CreateRecord;

class CreateFertilizationPlan extends CreateRecord
{
    protected static string $resource = FertilizationPlanResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['organization_id'] = tenant()->getTenantKey();
        $data['created_by'] = auth()->id();

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('edit', ['record' => $this->getRecord()]);
    }
}

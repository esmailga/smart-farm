<?php

namespace App\Filament\Org\Resources\IrrigationPlanResource\Pages;

use App\Filament\Org\Resources\IrrigationPlanResource;
use Filament\Resources\Pages\CreateRecord;

class CreateIrrigationPlan extends CreateRecord
{
    protected static string $resource = IrrigationPlanResource::class;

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

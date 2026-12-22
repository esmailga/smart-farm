<?php

namespace App\Filament\Admin\Resources\VettedProfessionalResource\Pages;

use App\Domains\Professionals\Models\VettedProfessional;
use App\Domains\Professionals\Services\Professionals;
use App\Filament\Admin\Resources\VettedProfessionalResource;
use Filament\Resources\Pages\EditRecord;

class EditVettedProfessional extends EditRecord
{
    protected static string $resource = VettedProfessionalResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [...$data, 'limit' => VettedProfessionalResource::limitState($data['permissions'] ?? [])];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['permissions'] = VettedProfessionalResource::limitFromState($data['limit'] ?? []);
        unset($data['limit'], $data['user_id'], $data['type']);

        return $data;
    }

    protected function afterSave(): void
    {
        /** @var VettedProfessional $professional */
        $professional = $this->getRecord();
        app(Professionals::class)->setLimit($professional, $professional->permissions);
    }

    protected function getHeaderActions(): array
    {
        return [VettedProfessionalResource::provideAction()->record($this->getRecord())];
    }
}

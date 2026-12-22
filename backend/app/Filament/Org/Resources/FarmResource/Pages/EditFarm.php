<?php

namespace App\Filament\Org\Resources\FarmResource\Pages;

use App\Domains\Farms\Models\Farm;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Filament\Org\Actions\RequestProfessionalAction;
use App\Filament\Org\Resources\FarmResource;
use Filament\Resources\Pages\EditRecord;

class EditFarm extends EditRecord
{
    protected static string $resource = FarmResource::class;

    /** Ask the platform for a doctor or engineer on this farm. */
    protected function getHeaderActions(): array
    {
        /** @var Farm $farm */
        $farm = $this->getRecord();

        return [
            RequestProfessionalAction::make(ProfessionalType::Doctor, $farm),
            RequestProfessionalAction::make(ProfessionalType::Engineer, $farm),
            ...parent::getHeaderActions(),
        ];
    }

    /**
     * The outline and location are edited on the farm map. They are geometry objects,
     * which Livewire cannot keep in the form state, so they stay out of the form.
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        unset($data['boundary'], $data['location']);

        return $data;
    }
}

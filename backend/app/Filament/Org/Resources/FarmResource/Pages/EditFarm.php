<?php

namespace App\Filament\Org\Resources\FarmResource\Pages;

use App\Filament\Org\Resources\FarmResource;
use Filament\Resources\Pages\EditRecord;

class EditFarm extends EditRecord
{
    protected static string $resource = FarmResource::class;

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

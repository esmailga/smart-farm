<?php

namespace App\Filament\Org\Resources\FarmResource\Pages;

use App\Domains\Farms\Models\Farm;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Filament\Org\Actions\RequestOnSiteVisitAction;
use App\Filament\Org\Actions\RequestProfessionalAction;
use App\Filament\Org\Resources\FarmResource;
use Filament\Resources\Pages\EditRecord;

class EditFarm extends EditRecord
{
    protected static string $resource = FarmResource::class;

    /** Ask the platform for a doctor or engineer, or an on-site visit, on this farm. */
    protected function getHeaderActions(): array
    {
        /** @var Farm $farm */
        $farm = $this->getRecord();

        return [
            RequestProfessionalAction::make(ProfessionalType::Doctor, $farm),
            RequestProfessionalAction::make(ProfessionalType::Engineer, $farm),
            RequestOnSiteVisitAction::make(ProfessionalType::Doctor, $farm),
            RequestOnSiteVisitAction::make(ProfessionalType::Engineer, $farm),
            ...parent::getHeaderActions(),
        ];
    }

    /**
     * The outline is edited on the farm map and cannot be held in Livewire form state.
     * Coordinates are hydrated into virtual latitude/longitude inputs for the settings form.
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Farm $farm */
        $farm = $this->getRecord();

        $data['latitude'] = $farm->location ? round($farm->location->getLatitude(), 6) : null;
        $data['longitude'] = $farm->location ? round($farm->location->getLongitude(), 6) : null;
        $data['map_zoom'] = $farm->map_zoom ?? (int) config('map.default_farm_zoom', 17);
        $data['map_locked'] = (bool) $farm->map_locked;
        unset($data['boundary'], $data['location']);

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        /** @var Farm $farm */
        $farm = $this->getRecord();

        return FarmResource::prepareMapData($data, $farm);
    }
}

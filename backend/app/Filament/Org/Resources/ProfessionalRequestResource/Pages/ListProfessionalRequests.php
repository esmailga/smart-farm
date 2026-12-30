<?php

namespace App\Filament\Org\Resources\ProfessionalRequestResource\Pages;

use App\Domains\Professionals\Enums\ProfessionalType;
use App\Filament\Org\Actions\RequestOnSiteVisitAction;
use App\Filament\Org\Actions\RequestProfessionalAction;
use App\Filament\Org\Resources\ProfessionalRequestResource;
use Filament\Resources\Pages\ListRecords;

class ListProfessionalRequests extends ListRecords
{
    protected static string $resource = ProfessionalRequestResource::class;

    protected function getHeaderActions(): array
    {
        return [
            RequestProfessionalAction::make(ProfessionalType::Doctor),
            RequestProfessionalAction::make(ProfessionalType::Engineer),
            RequestOnSiteVisitAction::make(ProfessionalType::Doctor),
            RequestOnSiteVisitAction::make(ProfessionalType::Engineer),
        ];
    }
}

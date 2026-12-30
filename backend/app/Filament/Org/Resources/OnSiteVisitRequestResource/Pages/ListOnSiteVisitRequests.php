<?php

namespace App\Filament\Org\Resources\OnSiteVisitRequestResource\Pages;

use App\Domains\Professionals\Enums\ProfessionalType;
use App\Filament\Org\Actions\RequestOnSiteVisitAction;
use App\Filament\Org\Resources\OnSiteVisitRequestResource;
use Filament\Resources\Pages\ListRecords;

class ListOnSiteVisitRequests extends ListRecords
{
    protected static string $resource = OnSiteVisitRequestResource::class;

    protected function getHeaderActions(): array
    {
        return [
            RequestOnSiteVisitAction::make(ProfessionalType::Doctor),
            RequestOnSiteVisitAction::make(ProfessionalType::Engineer),
        ];
    }
}

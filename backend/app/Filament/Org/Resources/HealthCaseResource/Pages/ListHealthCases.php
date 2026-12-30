<?php

namespace App\Filament\Org\Resources\HealthCaseResource\Pages;

use App\Domains\Professionals\Enums\ProfessionalType;
use App\Filament\Org\Actions\RequestOnSiteVisitAction;
use App\Filament\Org\Resources\HealthCaseResource;
use Filament\Resources\Pages\ListRecords;

/** Cases are reported from the web app (map, plant card); this list is for follow-up. */
class ListHealthCases extends ListRecords
{
    protected static string $resource = HealthCaseResource::class;

    protected function getHeaderActions(): array
    {
        return [
            RequestOnSiteVisitAction::make(ProfessionalType::Doctor),
        ];
    }
}

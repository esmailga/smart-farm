<?php

namespace App\Filament\Org\Resources\LabTestResource\Pages;

use App\Domains\Professionals\Enums\ProfessionalType;
use App\Filament\Org\Actions\RequestOnSiteVisitAction;
use App\Filament\Org\Resources\LabTestResource;
use App\Filament\Org\Resources\LabTestResource\RequestTestAction;
use App\Filament\Org\Widgets\OverdueTests;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListLabTests extends ListRecords
{
    protected static string $resource = LabTestResource::class;

    protected function getHeaderWidgets(): array
    {
        return OverdueTests::rows() === [] ? [] : [OverdueTests::class];
    }

    protected function getHeaderActions(): array
    {
        return [
            RequestOnSiteVisitAction::make(ProfessionalType::Doctor),
            RequestOnSiteVisitAction::make(ProfessionalType::Engineer),
            RequestTestAction::make(),
            CreateAction::make(),
        ];
    }
}

<?php

namespace App\Filament\Org\Resources\EquipmentResource\Pages;

use App\Domains\Professionals\Enums\EngineerNeed;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Filament\Org\Actions\RequestOnSiteVisitAction;
use App\Filament\Org\Resources\EquipmentResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListEquipment extends ListRecords
{
    protected static string $resource = EquipmentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            RequestOnSiteVisitAction::make(ProfessionalType::Engineer, defaultNeed: EngineerNeed::Equipment),
            CreateAction::make(),
        ];
    }
}

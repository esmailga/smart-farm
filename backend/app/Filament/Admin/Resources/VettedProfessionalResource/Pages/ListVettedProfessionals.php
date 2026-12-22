<?php

namespace App\Filament\Admin\Resources\VettedProfessionalResource\Pages;

use App\Filament\Admin\Resources\VettedProfessionalResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListVettedProfessionals extends ListRecords
{
    protected static string $resource = VettedProfessionalResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}

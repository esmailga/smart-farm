<?php

namespace App\Filament\Admin\Resources\HealthConditionResource\Pages;

use App\Filament\Admin\Resources\HealthConditionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListHealthConditions extends ListRecords
{
    protected static string $resource = HealthConditionResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}

<?php

namespace App\Filament\Org\Resources\TaskResource\Pages;

use App\Filament\Org\Resources\TaskResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListTasks extends ListRecords
{
    protected static string $resource = TaskResource::class;

    protected function getHeaderActions(): array
    {
        return [TaskResource::settingsAction(), CreateAction::make()];
    }
}

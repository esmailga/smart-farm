<?php

namespace App\Filament\Org\Resources\IrrigationPlanResource\Pages;

use App\Filament\Org\Resources\IrrigationPlanResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditIrrigationPlan extends EditRecord
{
    protected static string $resource = IrrigationPlanResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }
}

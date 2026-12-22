<?php

namespace App\Filament\Admin\Resources\MeasurementRangeResource\Pages;

use App\Filament\Admin\Resources\MeasurementRangeResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListMeasurementRanges extends ListRecords
{
    protected static string $resource = MeasurementRangeResource::class;

    public function getSubheading(): string
    {
        return __('messages.measurement_ranges_intro');
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}

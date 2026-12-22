<?php

namespace App\Filament\Admin\Resources\TestIntervalResource\Pages;

use App\Filament\Admin\Resources\TestIntervalResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListTestIntervals extends ListRecords
{
    protected static string $resource = TestIntervalResource::class;

    public function getSubheading(): string
    {
        return __('messages.test_intervals_intro');
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}

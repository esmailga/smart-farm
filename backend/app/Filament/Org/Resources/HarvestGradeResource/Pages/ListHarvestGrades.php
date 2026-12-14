<?php

namespace App\Filament\Org\Resources\HarvestGradeResource\Pages;

use App\Domains\Inventory\Models\HarvestGrade;
use App\Filament\Org\Resources\HarvestGradeResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListHarvestGrades extends ListRecords
{
    protected static string $resource = HarvestGradeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // A starting list in the person's language; every name can be changed afterwards.
            Action::make('suggested')
                ->label(__('actions.add_suggested_grades'))
                ->color('gray')
                ->visible(fn () => HarvestGrade::query()->doesntExist() && HarvestGradeResource::canCreate())
                ->action(function (): void {
                    foreach (__('messages.suggested_grades') as $i => $name) {
                        HarvestGrade::query()->create(['name' => $name, 'sort' => $i]);
                    }
                }),
            CreateAction::make(),
        ];
    }
}

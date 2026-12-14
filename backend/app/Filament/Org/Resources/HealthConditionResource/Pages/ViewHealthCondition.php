<?php

namespace App\Filament\Org\Resources\HealthConditionResource\Pages;

use App\Domains\Health\Models\HealthCondition;
use App\Filament\Org\Resources\HealthConditionResource;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

class ViewHealthCondition extends ViewRecord
{
    protected static string $resource = HealthConditionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('customize')
                ->label(__('actions.customize'))
                ->icon(Heroicon::OutlinedPencilSquare)
                ->visible(fn (HealthCondition $record) => Gate::allows('customize', $record))
                ->action(function (HealthCondition $record): void {
                    $copy = $record->customizeFor((string) tenant()->getTenantKey());
                    $this->redirect(HealthConditionResource::getUrl('edit', ['record' => $copy]));
                }),
            EditAction::make(),
        ];
    }
}

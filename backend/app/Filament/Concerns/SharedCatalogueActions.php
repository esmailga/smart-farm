<?php

namespace App\Filament\Concerns;

use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Row actions for crops, varieties, rootstocks and the health knowledge base in the organization panel:
 * customise a platform item (own copy), edit or remove own items, and go back to
 * the platform version.
 */
final class SharedCatalogueActions
{
    /**
     * @param  class-string  $resource
     * @param  string|\Closure(Model): bool|null  $inUse  column on plants that stores this item's root id,
     *                                                    or a check that the item is still used
     * @return list<Action>
     */
    public static function make(string $resource, string|\Closure|null $inUse): array
    {
        return [
            Action::make('customize')
                ->label(__('actions.customize'))
                ->icon(Heroicon::OutlinedPencilSquare)
                ->visible(fn (Model $record) => Gate::allows('customize', $record))
                ->action(function (Model $record, $livewire) use ($resource): void {
                    $copy = $record->customizeFor((string) tenant()->getTenantKey());
                    $livewire->redirect($resource::getUrl('edit', ['record' => $copy]));
                }),
            EditAction::make(),
            Action::make('reset')
                ->label(__('actions.reset_to_platform'))
                ->icon(Heroicon::OutlinedArrowUturnLeft)
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription(__('messages.catalogue_reset_confirm'))
                ->visible(fn (Model $record) => $record->getAttribute('base_id') !== null && Gate::allows('update', $record))
                ->action(fn (Model $record) => $record->forceDelete()),
            DeleteAction::make()
                ->visible(fn (Model $record) => $record->getAttribute('base_id') === null && Gate::allows('delete', $record))
                ->before(function (Model $record, DeleteAction $action) use ($inUse): void {
                    $used = match (true) {
                        $inUse instanceof \Closure => $inUse($record),
                        is_string($inUse) => DB::table('plants')->where($inUse, $record->getKey())->whereNull('deleted_at')->exists(),
                        default => false,
                    };
                    if ($used) {
                        Notification::make()->danger()->title(__('messages.catalogue_in_use'))->send();
                        $action->cancel();
                    }
                }),
        ];
    }
}

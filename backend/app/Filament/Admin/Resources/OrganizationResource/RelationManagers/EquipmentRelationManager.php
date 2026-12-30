<?php

namespace App\Filament\Admin\Resources\OrganizationResource\RelationManagers;

use App\Domains\Equipment\Enums\EquipmentStatus;
use App\Domains\Equipment\Models\Equipment;
use App\Filament\Admin\Resources\ClientEquipmentResource;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Read-only list of an organization's equipment and maintenance counts. */
class EquipmentRelationManager extends RelationManager
{
    protected static string $relationship = 'equipment';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('resources.equipment.plural');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withoutGlobalScopes()->whereNull('deleted_at')->with(['farm', 'type'])->withCount('maintenance'))
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))->searchable()
                    ->description(fn (Equipment $record) => $record->type?->name),
                TextColumn::make('farm.name')->label(__('fields.farm'))->placeholder(__('fields.whole_organization')),
                TextColumn::make('status')->label(__('fields.status'))->badge(),
                TextColumn::make('current_hours')->label(__('fields.current_hours'))->placeholder('—'),
                TextColumn::make('maintenance_count')->label(__('resources.maintenance_log.plural')),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('fields.status'))->options(EquipmentStatus::class),
            ])
            ->recordActions([
                Action::make('view')->label(__('actions.view'))->icon(Heroicon::OutlinedEye)
                    ->url(fn (Equipment $record) => ClientEquipmentResource::getUrl('view', ['record' => $record])),
            ])
            ->defaultSort('updated_at', 'desc');
    }
}

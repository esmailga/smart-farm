<?php

namespace App\Filament\Admin\Resources\OrganizationResource\RelationManagers;

use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Blueprints\Models\ClientRecord;
use App\Domains\Blueprints\Services\ClientRecords;
use App\Filament\Admin\Resources\ClientRecordResource;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Read-only org/farm copies of crops, calendars, fertilization and irrigation plans. */
class ClientRecordsRelationManager extends RelationManager
{
    protected static string $relationship = 'clientRecords';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('resources.client_record.plural');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['farm', 'crop']))
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))->state(fn (ClientRecord $record) => ClientRecordResource::title($record))
                    ->description(fn (ClientRecord $record) => $record->kind->getLabel()),
                TextColumn::make('farm.name')->label(__('fields.farm'))->placeholder(__('fields.whole_organization')),
                TextColumn::make('crop.name')->label(__('fields.crop')),
                TextColumn::make('differences')->label(__('fields.blueprint_differences'))->badge()
                    ->state(function (ClientRecord $record): string {
                        $count = app(ClientRecords::class)->differences($record);

                        return match ($count) {
                            null => __('blueprints.own'),
                            0 => __('blueprints.no_differences'),
                            default => __('blueprints.differences', ['count' => $count]),
                        };
                    }),
                TextColumn::make('changed_at')->label(__('fields.updated_at'))->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('kind')->label(__('fields.type'))->options(BlueprintKind::class),
            ])
            ->recordActions([
                Action::make('view')->label(__('actions.view'))->icon(Heroicon::OutlinedEye)
                    ->url(fn (ClientRecord $record) => ClientRecordResource::getUrl('view', ['record' => $record])),
            ])
            ->defaultSort('changed_at', 'desc');
    }
}

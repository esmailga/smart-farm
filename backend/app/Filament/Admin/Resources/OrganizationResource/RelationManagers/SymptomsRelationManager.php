<?php

namespace App\Filament\Admin\Resources\OrganizationResource\RelationManagers;

use App\Domains\Health\Enums\AffectedPart;
use App\Domains\Health\Models\Symptom;
use App\Filament\Admin\Resources\ClientSymptomResource;
use App\Filament\Concerns\CatalogueSchema;
use App\Filament\Concerns\HealthSchema;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Read-only list of an organization's own and customized symptoms. */
class SymptomsRelationManager extends RelationManager
{
    protected static string $relationship = 'symptoms';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('resources.symptom.plural');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withoutGlobalScopes()->whereNull('deleted_at'))
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))->searchable(query: HealthSchema::nameSearch('symptoms')),
                TextColumn::make('affected_part')->label(__('fields.affected_part'))->badge(),
                CatalogueSchema::sourceColumn(),
                CatalogueSchema::activeColumn(),
                TextColumn::make('updated_at')->label(__('fields.updated_at'))->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('affected_part')->label(__('fields.affected_part'))->options(AffectedPart::class),
            ])
            ->recordActions([
                Action::make('view')->label(__('actions.view'))->icon(Heroicon::OutlinedEye)
                    ->url(fn (Symptom $record) => ClientSymptomResource::getUrl('view', ['record' => $record])),
            ])
            ->defaultSort('updated_at', 'desc');
    }
}

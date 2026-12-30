<?php

namespace App\Filament\Admin\Resources\OrganizationResource\RelationManagers;

use App\Domains\Health\Enums\ConditionType;
use App\Domains\Health\Models\HealthCondition;
use App\Filament\Admin\Resources\ClientHealthConditionResource;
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

/** Read-only list of an organization's own and customized diseases/pests and treatments. */
class HealthConditionsRelationManager extends RelationManager
{
    protected static string $relationship = 'healthConditions';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('resources.health_condition.plural');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withoutGlobalScopes()->whereNull('deleted_at')->withCount(['symptomLinks', 'treatments']))
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))->searchable(query: HealthSchema::nameSearch('health_conditions'))
                    ->description(fn (HealthCondition $record) => HealthSchema::scientificName($record)),
                HealthSchema::typeColumn(),
                TextColumn::make('symptom_links_count')->label(__('fields.symptoms_count')),
                TextColumn::make('treatments_count')->label(__('fields.treatments_count')),
                CatalogueSchema::sourceColumn(),
                TextColumn::make('updated_at')->label(__('fields.updated_at'))->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('type')->label(__('fields.condition_type'))->options(ConditionType::class),
            ])
            ->recordActions([
                Action::make('view')->label(__('actions.view'))->icon(Heroicon::OutlinedEye)
                    ->url(fn (HealthCondition $record) => ClientHealthConditionResource::getUrl('view', ['record' => $record])),
            ])
            ->defaultSort('updated_at', 'desc');
    }
}

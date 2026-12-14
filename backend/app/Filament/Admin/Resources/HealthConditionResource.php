<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Health\Enums\ConditionType;
use App\Domains\Health\Models\HealthCondition;
use App\Filament\Admin\Resources\HealthConditionResource\Pages;
use App\Filament\Concerns\CatalogueSchema;
use App\Filament\Concerns\HealthSchema;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Shared\TreatmentsRelationManager;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Global diseases, pests and disorders, with their symptoms, crops and treatments. */
class HealthConditionResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = HealthCondition::class;

    protected static string $translationKey = 'health_condition';

    protected static ?string $navigationGroupKey = 'health';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBugAnt;

    protected static ?int $navigationSort = 1;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes()->whereNull('organization_id')->whereNull('deleted_at');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components(HealthSchema::conditionFields(
            null, HealthSchema::uniqueCode(HealthCondition::class, admin: true), admin: true,
        ));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))->searchable(query: HealthSchema::nameSearch('health_conditions'))
                    ->description(fn (HealthCondition $record) => HealthSchema::scientificName($record)),
                HealthSchema::typeColumn(),
                TextColumn::make('symptom_links_count')->label(__('fields.symptoms_count'))->counts('symptomLinks'),
                TextColumn::make('treatments_count')->label(__('fields.treatments_count'))->counts('treatments'),
                HealthSchema::reviewColumn(),
                CatalogueSchema::activeColumn(),
            ])
            ->filters([
                SelectFilter::make('type')->label(__('fields.condition_type'))->options(ConditionType::class),
                TernaryFilter::make('needs_review')->label(__('fields.needs_review')),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()])
            ->defaultSort('sort');
    }

    public static function getRelations(): array
    {
        return [TreatmentsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListHealthConditions::route('/'),
            'create' => Pages\CreateHealthCondition::route('/create'),
            'edit' => Pages\EditHealthCondition::route('/{record}/edit'),
        ];
    }
}

<?php

namespace App\Filament\Org\Resources;

use App\Domains\Health\Enums\ConditionType;
use App\Domains\Health\Models\HealthCondition;
use App\Filament\Concerns\CatalogueSchema;
use App\Filament\Concerns\HealthSchema;
use App\Filament\Concerns\SharedCatalogueActions;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\HealthConditionResource\Pages;
use App\Filament\Shared\TreatmentsRelationManager;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Diseases, pests and disorders this organization sees: the platform's (read them on the
 * view page, customise to change), customised copies and its own.
 */
class HealthConditionResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = HealthCondition::class;

    protected static string $translationKey = 'health_condition';

    protected static ?string $navigationGroupKey = 'health';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBugAnt;

    protected static ?int $navigationSort = 2;

    /** Scoped by visibleCatalogue(): platform items have no organization. */
    protected static bool $isScopedToTenant = false;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->visibleCatalogue();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components(HealthSchema::conditionFields(
            (string) tenant()->getTenantKey(), HealthSchema::uniqueCode(HealthCondition::class, admin: false),
        ));
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components(HealthSchema::conditionInfolist((string) tenant()->getTenantKey()));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))->searchable(query: HealthSchema::nameSearch('health_conditions'))
                    ->description(fn (HealthCondition $record) => HealthSchema::scientificName($record)),
                HealthSchema::typeColumn(),
                TextColumn::make('crops')->label(__('fields.crops'))->badge()->limitList(2)
                    ->state(fn (HealthCondition $record) => HealthSchema::cropNames($record, (string) tenant()->getTenantKey()) ?: [__('fields.any_crop')]),
                CatalogueSchema::sourceColumn(),
                HealthSchema::reviewColumn(),
                CatalogueSchema::activeColumn()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('type')->label(__('fields.condition_type'))->options(ConditionType::class),
                SelectFilter::make('crop')->label(__('fields.crop'))
                    ->options(fn () => HealthSchema::cropOptions((string) tenant()->getTenantKey()))
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn (Builder $q, string $crop) => $q->where(
                        fn (Builder $q) => $q->whereExists(fn ($s) => $s->from('health_condition_crops')
                            ->whereColumn('health_condition_crops.health_condition_id', 'health_conditions.id')->where('crop_id', $crop))
                            ->orWhereNotExists(fn ($s) => $s->from('health_condition_crops')
                                ->whereColumn('health_condition_crops.health_condition_id', 'health_conditions.id'))
                    ))),
            ])
            ->recordActions([ViewAction::make(), ...SharedCatalogueActions::make(static::class, null)])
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
            'view' => Pages\ViewHealthCondition::route('/{record}'),
            'edit' => Pages\EditHealthCondition::route('/{record}/edit'),
        ];
    }
}

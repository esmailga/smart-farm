<?php

namespace App\Filament\Org\Resources;

use App\Domains\Health\Enums\AffectedPart;
use App\Domains\Health\Models\Symptom;
use App\Filament\Concerns\CatalogueSchema;
use App\Filament\Concerns\HealthSchema;
use App\Filament\Concerns\SharedCatalogueActions;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\SymptomResource\Pages;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Symptoms this organization can record: the platform's, customised copies and its own. */
class SymptomResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = Symptom::class;

    protected static string $translationKey = 'symptom';

    protected static ?string $navigationGroupKey = 'health';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEye;

    protected static ?int $navigationSort = 3;

    /** Scoped by visibleCatalogue(): platform items have no organization. */
    protected static bool $isScopedToTenant = false;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->visibleCatalogue();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components(HealthSchema::symptomFields(HealthSchema::uniqueCode(Symptom::class, admin: false)));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('image_path')->label('')->disk('public')->imageSize(32),
                TextColumn::make('name')->label(__('fields.name'))->searchable(query: HealthSchema::nameSearch('symptoms'))
                    ->description(fn (Symptom $record) => $record->description ? str($record->description)->limit(90)->toString() : null),
                TextColumn::make('affected_part')->label(__('fields.affected_part'))->badge(),
                CatalogueSchema::sourceColumn(),
                CatalogueSchema::activeColumn(),
            ])
            ->filters([SelectFilter::make('affected_part')->label(__('fields.affected_part'))->options(AffectedPart::class)])
            ->recordActions(SharedCatalogueActions::make(static::class, null))
            ->defaultSort('sort');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSymptoms::route('/'),
            'create' => Pages\CreateSymptom::route('/create'),
            'edit' => Pages\EditSymptom::route('/{record}/edit'),
        ];
    }
}

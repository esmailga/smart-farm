<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Health\Enums\AffectedPart;
use App\Domains\Health\Models\Symptom;
use App\Filament\Admin\Resources\SymptomResource\Pages;
use App\Filament\Concerns\CatalogueSchema;
use App\Filament\Concerns\HealthSchema;
use App\Filament\Concerns\TranslatedResource;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Global symptoms every organization starts from. */
class SymptomResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = Symptom::class;

    protected static string $translationKey = 'symptom';

    protected static ?string $navigationGroupKey = 'health';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEye;

    protected static ?int $navigationSort = 2;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes()->whereNull('organization_id')->whereNull('deleted_at');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components(HealthSchema::symptomFields(HealthSchema::uniqueCode(Symptom::class, admin: true)));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('image_path')->label('')->disk('public')->imageSize(32),
                TextColumn::make('name')->label(__('fields.name'))->searchable(query: HealthSchema::nameSearch('symptoms')),
                TextColumn::make('affected_part')->label(__('fields.affected_part'))->badge(),
                TextColumn::make('code')->label(__('fields.code'))->toggleable(isToggledHiddenByDefault: true),
                CatalogueSchema::activeColumn(),
            ])
            ->filters([SelectFilter::make('affected_part')->label(__('fields.affected_part'))->options(AffectedPart::class)])
            ->recordActions([EditAction::make(), DeleteAction::make()])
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

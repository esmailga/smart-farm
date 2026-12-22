<?php

namespace App\Filament\Org\Resources;

use App\Domains\Catalogue\Enums\CropCategory;
use App\Domains\Catalogue\Models\Crop;
use App\Filament\Concerns\CatalogueSchema;
use App\Filament\Concerns\SharedCatalogueActions;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\CropResource\Pages;
use App\Filament\Org\Resources\CropResource\RelationManagers;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Crops this organization can plant: the platform's, customised copies and its own. */
class CropResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = Crop::class;

    protected static string $translationKey = 'crop';

    protected static ?string $navigationGroupKey = 'catalogue';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static ?int $navigationSort = 1;

    /** Scoped by visibleCatalogue(): platform items have no organization. */
    protected static bool $isScopedToTenant = false;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->visibleCatalogue();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components(CatalogueSchema::cropFields(
            codeRule: fn (?Crop $record) => function (string $attribute, mixed $value, \Closure $fail) use ($record): void {
                // Codes stay unique in what the organization sees, because file imports match crops by code.
                $taken = Crop::query()->visibleCatalogue()->where('crops.code', $value)
                    ->when($record, fn ($q) => $q->whereKeyNot($record->getKey()))->exists();
                if ($taken) {
                    $fail(__('validation.unique', ['attribute' => __('fields.code')]));
                }
            },
        ));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                CatalogueSchema::imageColumn(),
                TextColumn::make('name')->label(__('fields.name'))->searchable(query: fn (Builder $query, string $search) => $query->whereRaw('crops.name::text ILIKE ?', ['%'.$search.'%'])),
                TextColumn::make('category')->label(__('fields.crop_category'))->badge(),
                TextColumn::make('lifecycle')->label(__('fields.crop_lifecycle')),
                CatalogueSchema::sourceColumn(),
                CatalogueSchema::activeColumn(),
            ])
            ->filters([SelectFilter::make('category')->label(__('fields.crop_category'))->options(CropCategory::class)])
            ->recordActions(SharedCatalogueActions::make(static::class, 'crop_id'))
            ->defaultSort('sort');
    }

    public static function getRelations(): array
    {
        return [RelationManagers\GrowthStagesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCrops::route('/'),
            'create' => Pages\CreateCrop::route('/create'),
            'edit' => Pages\EditCrop::route('/{record}/edit'),
        ];
    }
}

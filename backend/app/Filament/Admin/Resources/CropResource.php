<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Catalogue\Enums\CropCategory;
use App\Domains\Catalogue\Models\Crop;
use App\Filament\Admin\Resources\CropResource\Pages;
use App\Filament\Admin\Resources\CropResource\RelationManagers;
use App\Filament\Concerns\CatalogueSchema;
use App\Filament\Concerns\TranslatedResource;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** The global crop catalogue every organization starts from. */
class CropResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = Crop::class;

    protected static string $translationKey = 'crop';

    protected static ?string $navigationGroupKey = 'catalogue';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static ?int $navigationSort = 1;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes()->whereNull('organization_id')->whereNull('deleted_at');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components(CatalogueSchema::cropFields(
            withPicture: true,
            codeRule: fn (?Crop $record) => function (string $attribute, mixed $value, \Closure $fail) use ($record): void {
                $taken = Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->whereNull('deleted_at')
                    ->where('code', $value)->when($record, fn ($q) => $q->whereKeyNot($record->getKey()))->exists();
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
                TextColumn::make('name')->label(__('fields.name'))->searchable(query: fn (Builder $query, string $search) => $query->whereRaw('name::text ILIKE ?', ['%'.$search.'%'])),
                TextColumn::make('code')->label(__('fields.code'))->searchable(),
                TextColumn::make('category')->label(__('fields.crop_category'))->badge(),
                TextColumn::make('lifecycle')->label(__('fields.crop_lifecycle')),
                TextColumn::make('varieties_count')->label(__('fields.varieties_count'))
                    ->counts(['varieties' => fn (Builder $q) => $q->withoutGlobalScopes()->whereNull('organization_id')->whereNull('deleted_at')]),
                CatalogueSchema::activeColumn(),
            ])
            ->filters([SelectFilter::make('category')->label(__('fields.crop_category'))->options(CropCategory::class)])
            ->recordActions([EditAction::make()])
            ->defaultSort('sort');
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\VarietiesRelationManager::class,
            RelationManagers\RootstocksRelationManager::class,
            RelationManagers\GrowthStagesRelationManager::class,
        ];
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

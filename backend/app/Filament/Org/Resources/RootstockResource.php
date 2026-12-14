<?php

namespace App\Filament\Org\Resources;

use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\Rootstock;
use App\Filament\Concerns\CatalogueSchema;
use App\Filament\Concerns\SharedCatalogueActions;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\RootstockResource\Pages;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Rootstocks trees can be grafted on. */
class RootstockResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = Rootstock::class;

    protected static string $translationKey = 'rootstock';

    protected static ?string $navigationGroupKey = 'catalogue';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowDownOnSquareStack;

    protected static ?int $navigationSort = 3;

    /** Scoped by visibleCatalogue(): platform items have no organization. */
    protected static bool $isScopedToTenant = false;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->visibleCatalogue();
    }

    /** @return array<string, string> root crop id => name */
    public static function cropOptions(): array
    {
        return Crop::query()->visibleCatalogue()->orderBy('sort')->get()
            ->mapWithKeys(fn (Crop $crop) => [$crop->rootId() => $crop->name])->all();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            Select::make('crop_id')->label(__('fields.crop'))->options(fn () => static::cropOptions())->required()->searchable()
                ->in(fn () => array_keys(static::cropOptions()))
                ->disabled(fn (?Rootstock $record) => $record?->base_id !== null)
                ->dehydrated(fn (?Rootstock $record) => $record?->base_id === null),
            ...CatalogueSchema::childFields(withOrigin: false),
        ]);
    }

    public static function table(Table $table): Table
    {
        $crops = static::cropOptions();

        return $table
            ->columns(array_values(array_filter([
                TextColumn::make('name')->label(__('fields.name'))->searchable(query: fn (Builder $query, string $search) => $query->whereRaw($query->getModel()->getTable().'.name::text ILIKE ?', ['%'.$search.'%'])),
                TextColumn::make('crop_id')->label(__('fields.crop'))->formatStateUsing(fn (?string $state) => $crops[$state] ?? ''),
                false ? TextColumn::make('origin')->label(__('fields.variety_origin')) : null,
                CatalogueSchema::sourceColumn(),
                CatalogueSchema::activeColumn(),
            ])))
            ->filters([SelectFilter::make('crop_id')->label(__('fields.crop'))->options($crops)])
            ->recordActions(SharedCatalogueActions::make(static::class, 'rootstock_id'))
            ->defaultSort('sort');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRootstocks::route('/'),
            'create' => Pages\CreateRootstock::route('/create'),
            'edit' => Pages\EditRootstock::route('/{record}/edit'),
        ];
    }
}

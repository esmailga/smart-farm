<?php

namespace App\Filament\Org\Resources;

use App\Domains\Inventory\Models\Warehouse;
use App\Filament\Concerns\InventorySchema;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\WarehouseResource\Pages;
use App\Support\Filament\PanelFarms;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Stores on one farm or shared by the whole organization. */
class WarehouseResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = Warehouse::class;

    protected static string $translationKey = 'warehouse';

    protected static ?string $navigationGroupKey = 'inventory';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static ?int $navigationSort = 5;

    public static function getEloquentQuery(): Builder
    {
        return PanelFarms::limit(parent::getEloquentQuery(), 'warehouses.farm_id');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('name')->label(__('fields.name'))->required()->maxLength(255),
            TextInput::make('code')->label(__('fields.code'))->maxLength(32)
                ->unique(ignoreRecord: true, modifyRuleUsing: fn ($rule) => $rule->where('organization_id', tenant()?->getTenantKey())->whereNull('deleted_at')),
            Select::make('farm_id')->label(__('fields.farm'))
                ->relationship('farm', 'name', fn (Builder $query) => PanelFarms::limit($query, 'farms.id'))
                ->placeholder(__('fields.whole_organization'))
                ->helperText(__('fields.warehouse_farm_help')),
            Toggle::make('is_active')->label(__('fields.is_active'))->default(true),
            Textarea::make('notes')->label(__('fields.notes'))->maxLength(2000)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->select('warehouses.*')->selectRaw(
                '(SELECT SUM(b.quantity_base * b.average_cost) FROM inventory_balances b WHERE b.warehouse_id = warehouses.id) AS stock_value'
            ))
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))->searchable()->sortable(),
                TextColumn::make('code')->label(__('fields.code')),
                TextColumn::make('farm.name')->label(__('fields.farm'))->placeholder(__('fields.whole_organization')),
                TextColumn::make('stock_value')->label(__('fields.stock_value'))->formatStateUsing(fn ($state) => InventorySchema::money($state)),
                IconColumn::make('is_active')->label(__('fields.is_active'))->boolean(),
            ])
            ->filters([SelectFilter::make('farm_id')->label(__('fields.farm'))->relationship('farm', 'name', fn (Builder $query) => PanelFarms::limit($query, 'farms.id'))])
            ->recordActions([EditAction::make()])
            ->defaultSort('name');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListWarehouses::route('/'),
            'create' => Pages\CreateWarehouse::route('/create'),
            'edit' => Pages\EditWarehouse::route('/{record}/edit'),
        ];
    }
}

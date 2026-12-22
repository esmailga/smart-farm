<?php

namespace App\Filament\Org\Resources;

use App\Domains\Inventory\Enums\ItemType;
use App\Domains\Inventory\Models\InventoryBalance;
use App\Domains\Inventory\Models\StockMovement;
use App\Filament\Concerns\InventorySchema;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\InventoryBalanceResource\Pages;
use App\Support\Filament\PanelFarms;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** What is in each warehouse now, and what it is worth at average cost. */
class InventoryBalanceResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = InventoryBalance::class;

    protected static string $translationKey = 'inventory_balance';

    protected static ?string $navigationGroupKey = 'inventory';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?int $navigationSort = 1;

    public static function canViewAny(): bool
    {
        return auth()->user()?->can('viewAny', StockMovement::class) ?? false;
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        return PanelFarms::requiredFeature() === null ? $query
            : $query->whereHas('warehouse', fn (Builder $q) => PanelFarms::limit($q));
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['item', 'warehouse.farm'])->where('quantity_base', '>', 0))
            ->columns([
                TextColumn::make('item.name')->label(__('resources.inventory_item.singular'))->searchable(),
                TextColumn::make('item.type')->label(__('fields.item_type'))->badge(),
                TextColumn::make('warehouse.name')->label(__('resources.warehouse.singular'))
                    ->description(fn (InventoryBalance $record) => $record->warehouse->farm?->name ?? __('fields.whole_organization')),
                TextColumn::make('quantity_base')->label(__('fields.in_stock'))->sortable()
                    ->formatStateUsing(fn ($state, InventoryBalance $record) => InventorySchema::quantity($state, $record->item->baseUnit())),
                TextColumn::make('average_cost')->label(__('fields.average_cost'))
                    ->formatStateUsing(fn ($state, InventoryBalance $record) => $state === null ? '' : InventorySchema::money($state).' / '.InventorySchema::symbol($record->item->baseUnit())),
                TextColumn::make('value')->label(__('fields.stock_value'))
                    ->state(fn (InventoryBalance $record) => $record->value())
                    ->formatStateUsing(fn ($state) => InventorySchema::money($state)),
            ])
            ->filters([
                SelectFilter::make('warehouse_id')->label(__('resources.warehouse.singular'))->options(fn () => InventorySchema::warehouses()),
                SelectFilter::make('type')->label(__('fields.item_type'))->options(ItemType::class)
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($q, $v) => $q->whereHas('item', fn ($i) => $i->where('type', $v)))),
            ])
            ->defaultSort('updated_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListInventoryBalances::route('/')];
    }
}

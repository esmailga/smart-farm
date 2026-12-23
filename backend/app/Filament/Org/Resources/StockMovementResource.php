<?php

namespace App\Filament\Org\Resources;

use App\Domains\Inventory\Enums\MovementType;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\StockMovement;
use App\Filament\Concerns\InventorySchema;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\StockMovementResource\Pages;
use App\Support\Filament\PanelFarms;
use App\Support\LocalDay;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/** The stock ledger: receipts, use, sales, losses, adjustments and transfers. */
class StockMovementResource extends Resource
{
    use TranslatedResource;

    public const TRANSFER = 'transfer';

    protected static ?string $model = StockMovement::class;

    protected static string $translationKey = 'stock_movement';

    protected static ?string $navigationGroupKey = 'inventory';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static ?int $navigationSort = 3;

    /** @return array<string, string> */
    public static function entryTypes(): array
    {
        $types = [];
        foreach (MovementType::manual() as $type) {
            if (Gate::allows('enter', [StockMovement::class, $type])) {
                $types[$type->value] = $type->getLabel();
            }
        }
        if (Gate::allows('enter', [StockMovement::class, null])) {
            $types[self::TRANSFER] = __('fields.transfer');
        }

        return $types;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereHas('warehouse', fn (Builder $q) => PanelFarms::limit($q));
    }

    public static function form(Schema $schema): Schema
    {
        $type = fn (Get $get) => (string) $get('type');
        $item = fn (Get $get) => $get('item_id') ? InventoryItem::query()->find($get('item_id')) : null;

        return $schema->columns(2)->components([
            Select::make('type')->label(__('fields.movement_type'))->options(fn () => static::entryTypes())->in(fn () => array_keys(static::entryTypes()))->required()->live()
                ->default(fn () => array_key_first(static::entryTypes())),
            DateTimePicker::make('occurred_at')->label(__('fields.occurred_at'))->required()->default(fn () => now())
                ->maxDate(fn () => LocalDay::clock(now()->addDay(), tenant()->timezone)),
            Select::make('item_id')->label(__('resources.inventory_item.singular'))->options(fn () => InventorySchema::items())->required()->searchable()->live()
                ->afterStateUpdated(fn ($set, $state) => $set('unit', InventoryItem::query()->find($state)?->default_unit)),
            Select::make('warehouse_id')->label(fn (Get $get) => $type($get) === self::TRANSFER ? __('fields.from_warehouse') : __('resources.warehouse.singular'))
                ->options(fn () => InventorySchema::warehouses())->required(),
            Select::make('to_warehouse_id')->label(__('fields.to_warehouse'))
                ->options(fn () => InventorySchema::warehouses())
                ->visible(fn (Get $get) => $type($get) === self::TRANSFER)->required(fn (Get $get) => $type($get) === self::TRANSFER)
                ->different('warehouse_id'),
            TextInput::make('quantity')->label(__('fields.quantity'))->numeric()->required()->gt(0),
            Select::make('unit')->label(__('fields.unit'))->required()
                ->options(fn (Get $get) => InventorySchema::units($item($get)?->dimension->value)),
            TextInput::make('total_cost')->label(__('fields.total_cost'))->numeric()->minValue(0)
                ->helperText(__('fields.total_cost_help'))
                ->visible(fn (Get $get) => in_array($type($get), [MovementType::Purchase->value, MovementType::AdjustmentIn->value], true)),
            TextInput::make('total_price')->label(__('fields.total_price'))->numeric()->minValue(0)
                ->visible(fn (Get $get) => $type($get) === MovementType::Sale->value),
            TextInput::make('counterparty')->label(fn (Get $get) => $type($get) === MovementType::Sale->value ? __('fields.buyer') : __('fields.supplier'))
                ->maxLength(255)
                ->visible(fn (Get $get) => in_array($type($get), [MovementType::Purchase->value, MovementType::Sale->value], true)),
            TextInput::make('reference')->label(__('fields.reference'))->maxLength(255)->helperText(__('fields.reference_help')),
            Textarea::make('notes')->label(__('fields.notes'))->maxLength(2000)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['item', 'warehouse']))
            ->columns([
                TextColumn::make('occurred_at')->label(__('fields.occurred_at'))->dateTime('Y-m-d H:i')->sortable(),
                TextColumn::make('type')->label(__('fields.movement_type'))->badge(),
                TextColumn::make('item.name')->label(__('resources.inventory_item.singular'))->searchable(),
                TextColumn::make('warehouse.name')->label(__('resources.warehouse.singular')),
                TextColumn::make('quantity_base')->label(__('fields.quantity'))
                    ->formatStateUsing(fn ($state, StockMovement $record) => InventorySchema::quantity($state, $record->item->baseUnit())),
                TextColumn::make('total_cost')->label(__('fields.total_cost'))->formatStateUsing(fn ($state, StockMovement $record) => InventorySchema::money($state, $record->currency)),
                TextColumn::make('total_price')->label(__('fields.total_price'))->formatStateUsing(fn ($state, StockMovement $record) => InventorySchema::money($state, $record->currency))->toggleable()
                    ->visible(fn () => Gate::allows('viewPrices', StockMovement::class)),
                TextColumn::make('balance_after')->label(__('fields.balance_after'))
                    ->formatStateUsing(fn ($state, StockMovement $record) => InventorySchema::quantity($state, $record->item->baseUnit()))->toggleable(),
                TextColumn::make('reference')->label(__('fields.reference'))->searchable()->toggleable(),
                TextColumn::make('counterparty')->label(__('fields.counterparty'))->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('type')->label(__('fields.movement_type'))->options(MovementType::class),
                SelectFilter::make('warehouse_id')->label(__('resources.warehouse.singular'))->options(fn () => InventorySchema::warehouses()),
                SelectFilter::make('item_id')->label(__('resources.inventory_item.singular'))->options(fn () => InventorySchema::items())->searchable(),
                Filter::make('period')->schema([
                    DatePicker::make('from')->label(__('fields.from')),
                    DatePicker::make('until')->label(__('fields.until')),
                ])->query(fn (Builder $query, array $data) => $query
                    ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('occurred_at', '>=', $d))
                    ->when($data['until'] ?? null, fn ($q, $d) => $q->whereDate('occurred_at', '<=', $d))),
            ])
            ->defaultSort('occurred_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListStockMovements::route('/'),
            'create' => Pages\CreateStockMovement::route('/create'),
        ];
    }
}

<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Inventory\Enums\ItemType;
use App\Domains\Inventory\Models\InventoryBalance;
use App\Domains\Inventory\Models\InventoryItem;
use App\Filament\Admin\Concerns\ReadOnlyClientResource;
use App\Filament\Admin\Resources\ClientInventoryResource\Pages;
use App\Filament\Concerns\CatalogueSchema;
use App\Filament\Concerns\TranslatedResource;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Read-only view of organizations' stock items and warehouse balances. */
class ClientInventoryResource extends Resource
{
    use ReadOnlyClientResource;
    use TranslatedResource;

    protected static ?string $model = InventoryItem::class;

    protected static ?string $slug = 'client-inventory';

    protected static string $translationKey = 'client_inventory';

    protected static ?string $navigationGroupKey = 'client_data';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static ?int $navigationSort = 7;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes()
            ->whereNull('inventory_items.deleted_at')
            ->with(['organization', 'balances']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))->searchable()
                    ->description(fn (InventoryItem $record) => $record->active_ingredient ?: $record->manufacturer),
                TextColumn::make('organization.name')->label(__('resources.organization.singular'))->searchable(),
                TextColumn::make('type')->label(__('fields.item_type'))->badge(),
                TextColumn::make('on_hand')->label(__('fields.on_hand'))
                    ->state(fn (InventoryItem $record) => rtrim(rtrim(number_format((float) $record->balances->sum('quantity_base'), 2, '.', ''), '0'), '.').' '.$record->baseUnit()),
                CatalogueSchema::activeColumn(),
                TextColumn::make('updated_at')->label(__('fields.updated_at'))->since()->sortable(),
            ])
            ->filters([
                self::organizationFilter(),
                SelectFilter::make('type')->label(__('fields.item_type'))->options(ItemType::class),
            ])
            ->recordActions([ViewAction::make()])
            ->defaultSort('updated_at', 'desc');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make()->columns(3)->schema([
                TextEntry::make('organization.name')->label(__('resources.organization.singular')),
                TextEntry::make('name')->label(__('fields.name')),
                TextEntry::make('type')->label(__('fields.item_type'))->badge(),
                TextEntry::make('code')->label(__('fields.item_code'))->placeholder('—'),
                TextEntry::make('default_unit')->label(__('fields.default_unit')),
                IconEntry::make('is_active')->label(__('fields.is_active'))->boolean(),
                TextEntry::make('manufacturer')->label(__('fields.manufacturer'))->placeholder('—'),
                TextEntry::make('active_ingredient')->label(__('fields.active_ingredient'))->placeholder('—'),
                TextEntry::make('phi_days')->label(__('fields.phi_days'))->placeholder('—'),
                TextEntry::make('rei_hours')->label(__('fields.rei_hours'))->placeholder('—'),
                TextEntry::make('toxicity_class')->label(__('fields.toxicity_class'))->badge()->placeholder('—'),
                TextEntry::make('notes')->label(__('fields.notes'))->placeholder('—')->columnSpanFull(),
            ]),
            Section::make(__('resources.inventory_balance.plural'))->schema([
                RepeatableEntry::make('balances')->label(__('resources.inventory_balance.plural'))->hiddenLabel()->placeholder('—')
                    ->state(fn (InventoryItem $record) => $record->balances()->withoutGlobalScopes()->with('warehouse')->get()->map(fn (InventoryBalance $b) => [
                        'warehouse' => $b->warehouse?->name ?? '—',
                        'quantity' => rtrim(rtrim(number_format((float) $b->quantity_base, 2, '.', ''), '0'), '.').' '.$record->baseUnit(),
                        'cost' => $b->average_cost !== null ? number_format((float) $b->average_cost, 2) : '—',
                    ])->all())
                    ->table([
                        TableColumn::make(__('resources.warehouse.singular')),
                        TableColumn::make(__('fields.quantity')),
                        TableColumn::make(__('fields.average_cost')),
                    ])
                    ->schema([
                        TextEntry::make('warehouse')->weight('medium'),
                        TextEntry::make('quantity'),
                        TextEntry::make('cost'),
                    ]),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListClientInventory::route('/'),
            'view' => Pages\ViewClientInventory::route('/{record}'),
        ];
    }
}

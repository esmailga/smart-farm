<?php

namespace App\Filament\Org\Resources;

use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Health\Enums\ToxicityClass;
use App\Domains\Inventory\Enums\ItemType;
use App\Domains\Inventory\Models\HarvestGrade;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Reference\Enums\Dimension;
use App\Filament\Concerns\InventorySchema;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\InventoryItemResource\Pages;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Products and everything else kept in stock, including harvested crops. */
class InventoryItemResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = InventoryItem::class;

    protected static string $translationKey = 'inventory_item';

    protected static ?string $navigationGroupKey = 'inventory';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        $is = fn (ItemType ...$types) => fn (Get $get) => in_array(ItemType::tryFrom((string) ($get('type') instanceof ItemType ? $get('type')->value : $get('type'))), $types, true);

        return $schema->columns(2)->components([
            Select::make('type')->label(__('fields.item_type'))->options(ItemType::class)->required()->live()
                ->afterStateUpdated(function (Set $set, $state): void {
                    $type = $state instanceof ItemType ? $state : ItemType::tryFrom((string) $state);
                    if ($type) {
                        $set('dimension', $type->defaultDimension()->value);
                        $set('default_unit', $type->defaultDimension()->baseUnitCode());
                    }
                }),
            TextInput::make('name')->label(__('fields.name'))->required()->maxLength(255),
            TextInput::make('code')->label(__('fields.item_code'))->maxLength(64)
                ->unique(ignoreRecord: true, modifyRuleUsing: fn ($rule) => $rule->where('organization_id', tenant()?->getTenantKey())->whereNull('deleted_at')),
            Select::make('dimension')->label(__('fields.measured_by'))->options(InventorySchema::dimensions())->required()->live()
                ->default(Dimension::Mass->value)
                ->disabled(fn (?InventoryItem $record) => $record !== null)->dehydrated(fn (?InventoryItem $record) => $record === null)
                ->helperText(__('fields.measured_by_help'))
                ->afterStateUpdated(fn (Set $set, $state) => $set('default_unit', Dimension::tryFrom((string) $state)?->baseUnitCode())),
            Select::make('default_unit')->label(__('fields.default_unit'))->required()
                ->options(fn (Get $get, ?InventoryItem $record) => InventorySchema::units($record?->dimension->value ?? $get('dimension')))
                ->default('kg'),
            TextInput::make('reorder_level')->label(__('fields.reorder_level'))->numeric()->minValue(0)
                ->helperText(fn (Get $get, ?InventoryItem $record) => __('fields.reorder_level_help', [
                    'unit' => InventorySchema::symbol(Dimension::tryFrom((string) ($record?->dimension->value ?? $get('dimension')))?->baseUnitCode() ?? 'kg'),
                ])),

            Section::make(__('sections.product_details'))->columns(3)->columnSpanFull()
                ->visible($is(ItemType::Fertilizer, ItemType::Pesticide, ItemType::SeedSeedling))
                ->schema([
                    TextInput::make('manufacturer')->label(__('fields.manufacturer'))->maxLength(255),
                    TextInput::make('active_ingredient')->label(__('fields.active_ingredient'))->maxLength(255)
                        ->visible($is(ItemType::Fertilizer, ItemType::Pesticide)),
                    TextInput::make('n_pct')->label(__('fields.n_pct'))->numeric()->minValue(0)->maxValue(100)->visible($is(ItemType::Fertilizer)),
                    TextInput::make('p_pct')->label(__('fields.p_pct'))->numeric()->minValue(0)->maxValue(100)->visible($is(ItemType::Fertilizer)),
                    TextInput::make('k_pct')->label(__('fields.k_pct'))->numeric()->minValue(0)->maxValue(100)->visible($is(ItemType::Fertilizer)),
                    TextInput::make('phi_days')->label(__('fields.phi_days'))->integer()->minValue(0)->maxValue(365)
                        ->helperText(__('fields.phi_days_help'))->visible($is(ItemType::Pesticide)),
                    TextInput::make('rei_hours')->label(__('fields.rei_hours'))->integer()->minValue(0)->maxValue(2000)
                        ->helperText(__('fields.rei_hours_help'))->visible($is(ItemType::Pesticide)),
                    TextInput::make('registration_number')->label(__('fields.registration_number'))->maxLength(64)
                        ->visible($is(ItemType::Fertilizer, ItemType::Pesticide)),
                    TextInput::make('formulation')->label(__('fields.formulation'))->maxLength(32)
                        ->helperText(__('fields.formulation_help'))->visible($is(ItemType::Pesticide)),
                    Select::make('toxicity_class')->label(__('fields.toxicity_class'))->options(ToxicityClass::class)
                        ->visible($is(ItemType::Pesticide)),
                ]),

            Section::make(__('sections.harvested_crop'))->columns(3)->columnSpanFull()
                ->visible($is(ItemType::HarvestedCrop))
                ->schema([
                    Select::make('crop_id')->label(__('fields.crop'))->live()->required($is(ItemType::HarvestedCrop))
                        ->options(fn () => collect(app(CropCatalogue::class)->options((string) tenant()->getTenantKey()))->pluck('name', 'id')->all()),
                    Select::make('crop_variety_id')->label(__('fields.variety'))
                        ->options(fn (Get $get) => collect(app(CropCatalogue::class)->byId((string) tenant()->getTenantKey())->get((string) $get('crop_id'))['varieties'] ?? [])->pluck('name', 'id')->all()),
                    Select::make('harvest_grade_id')->label(__('fields.harvest_grade'))
                        ->options(fn () => HarvestGrade::query()->orderBy('sort')->pluck('name', 'id')->all()),
                ]),

            Toggle::make('is_active')->label(__('fields.is_active'))->default(true),
            Textarea::make('notes')->label(__('fields.notes'))->maxLength(2000)->columnSpanFull(),
        ]);
    }

    /** Reorder level is entered in the item's base unit (kg, l or pieces). */
    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->select('inventory_items.*')->selectRaw(
                '(SELECT COALESCE(SUM(b.quantity_base), 0) FROM inventory_balances b WHERE b.item_id = inventory_items.id) AS stock_base,
                 (SELECT SUM(b.quantity_base * b.average_cost) FROM inventory_balances b WHERE b.item_id = inventory_items.id) AS stock_value'
            ))
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))->searchable()->sortable(),
                TextColumn::make('type')->label(__('fields.item_type'))->badge(),
                TextColumn::make('code')->label(__('fields.item_code'))->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('stock_base')->label(__('fields.in_stock'))
                    ->formatStateUsing(fn ($state, InventoryItem $record) => InventorySchema::quantity($state, $record->baseUnit()))
                    ->color(fn ($state, InventoryItem $record) => $record->reorder_level !== null && (float) $state <= (float) $record->reorder_level ? 'danger' : null)
                    ->icon(fn ($state, InventoryItem $record) => $record->reorder_level !== null && (float) $state <= (float) $record->reorder_level ? Heroicon::OutlinedExclamationTriangle : null),
                TextColumn::make('stock_value')->label(__('fields.stock_value'))->formatStateUsing(fn ($state) => InventorySchema::money($state)),
                IconColumn::make('is_active')->label(__('fields.is_active'))->boolean(),
            ])
            ->filters([
                SelectFilter::make('type')->label(__('fields.item_type'))->options(ItemType::class),
                TernaryFilter::make('low_stock')->label(__('fields.low_stock'))
                    ->queries(
                        true: fn (Builder $query) => $query->whereNotNull('reorder_level')->whereRaw('(SELECT COALESCE(SUM(quantity_base), 0) FROM inventory_balances b WHERE b.item_id = inventory_items.id) <= reorder_level'),
                        false: fn (Builder $query) => $query,
                    ),
            ])
            ->recordActions([EditAction::make()])
            ->defaultSort('name');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInventoryItems::route('/'),
            'create' => Pages\CreateInventoryItem::route('/create'),
            'edit' => Pages\EditInventoryItem::route('/{record}/edit'),
        ];
    }
}

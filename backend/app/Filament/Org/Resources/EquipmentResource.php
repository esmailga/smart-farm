<?php

namespace App\Filament\Org\Resources;

use App\Domains\Equipment\Enums\EquipmentStatus;
use App\Domains\Equipment\Enums\MaintenanceKind;
use App\Domains\Equipment\Models\Equipment;
use App\Domains\Equipment\Models\EquipmentType;
use App\Domains\Equipment\Services\EquipmentLogbook;
use App\Domains\Inventory\Enums\ItemType;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\Warehouse;
use App\Filament\Concerns\InventorySchema;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\EquipmentResource\Pages;
use App\Filament\Org\Resources\EquipmentResource\RelationManagers;
use App\Support\Filament\PanelFarms;
use App\Support\LocalDay;
use App\Support\Localization\Locales;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Number;
use Illuminate\Validation\ValidationException;

/** Machines and tools, their engine hours, service schedule and maintenance costs. */
class EquipmentResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = Equipment::class;

    protected static string $translationKey = 'equipment';

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?string $navigationGroupKey = 'equipment';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWrenchScrewdriver;

    protected static ?int $navigationSort = 1;

    public static function getEloquentQuery(): Builder
    {
        return PanelFarms::limit(parent::getEloquentQuery(), 'equipment.farm_id');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('sections.equipment_details'))->columns(2)->schema([
                TextInput::make('name')->label(__('fields.name'))->required()->maxLength(255),
                Select::make('equipment_type_id')->label(__('fields.equipment_type'))
                    ->options(fn () => static::typeOptions())->required()->searchable()->live()
                    ->afterStateUpdated(function ($set, $state, string $operation) {
                        if ($operation === 'create') {
                            $set('tracks_hours', (bool) EquipmentType::query()->find($state)?->tracks_hours);
                        }
                    }),
                TextInput::make('code')->label(__('fields.code'))->maxLength(32)
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn ($rule) => $rule->where('organization_id', tenant()?->getTenantKey())->whereNull('deleted_at')),
                Select::make('farm_id')->label(__('fields.farm'))->relationship('farm', 'name', fn (Builder $query) => PanelFarms::limit($query, 'farms.id'))
                    ->placeholder(__('fields.whole_organization'))->helperText(__('fields.equipment_farm_help')),
                Select::make('status')->label(__('fields.status'))->options(EquipmentStatus::class)->required()->default(EquipmentStatus::Active->value),
                TextInput::make('make')->label(__('fields.make'))->maxLength(255),
                TextInput::make('model')->label(__('fields.equipment_model'))->maxLength(255),
                TextInput::make('serial_number')->label(__('fields.serial_number'))->maxLength(255),
                TextInput::make('year')->label(__('fields.year'))->integer()->minValue(1950)->maxValue((int) date('Y') + 1),
                DatePicker::make('purchased_on')->label(__('fields.purchased_on'))->maxDate(fn () => tenant()->today()),
                TextInput::make('purchase_cost')->label(__('fields.purchase_cost'))->numeric()->minValue(0)
                    ->suffix(fn () => __('billing.currencies.'.(tenant()?->currency ?? 'YER'))),
            ]),
            Section::make(__('sections.engine_hours'))->columns(2)->schema([
                Toggle::make('tracks_hours')->label(__('fields.tracks_hours'))->live()->columnSpanFull(),
                TextInput::make('current_hours')->label(__('fields.current_hours'))->numeric()->minValue(0)->default(0)
                    ->helperText(__('fields.current_hours_help'))
                    ->disabledOn('edit')->dehydrated(fn (string $operation) => $operation === 'create'),
                TextInput::make('last_service_hours')->label(__('fields.last_service_hours'))->numeric()->minValue(0)->default(0)
                    ->helperText(__('fields.last_service_hours_help')),
                TextInput::make('service_interval_hours')->label(__('fields.service_interval_hours'))->numeric()->gt(0)
                    ->helperText(__('fields.service_interval_hours_help'))
                    ->required(fn (Get $get) => (bool) $get('tracks_hours')),
                TextInput::make('remind_before_hours')->label(__('fields.remind_before_hours'))->numeric()->minValue(0)->default(0)
                    ->helperText(__('fields.remind_before_hours_help')),
            ])->visible(fn (Get $get) => true),
            Textarea::make('notes')->label(__('fields.notes'))->maxLength(2000)->columnSpanFull(),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('sections.equipment_details'))->columns(3)->schema([
                TextEntry::make('type.name')->label(__('fields.equipment_type')),
                TextEntry::make('farm.name')->label(__('fields.farm'))->placeholder(__('fields.whole_organization')),
                TextEntry::make('status')->label(__('fields.status'))->badge(),
                TextEntry::make('code')->label(__('fields.code'))->placeholder('—'),
                TextEntry::make('make_model')->label(__('fields.make'))
                    ->state(fn (Equipment $record) => trim("{$record->make} {$record->model}") ?: null)->placeholder('—'),
                TextEntry::make('serial_number')->label(__('fields.serial_number'))->placeholder('—'),
            ]),
            Section::make(__('sections.engine_hours'))->columns(3)->visible(fn (Equipment $record) => $record->tracks_hours)->schema([
                TextEntry::make('current_hours')->label(__('fields.current_hours'))->formatStateUsing(fn ($state) => static::hours($state)),
                TextEntry::make('next_service')->label(__('fields.next_service_at'))
                    ->state(fn (Equipment $record) => $record->nextServiceAt() !== null ? static::hours($record->nextServiceAt()) : null)->placeholder('—'),
                TextEntry::make('service_state')->label(__('fields.service_state'))->badge()
                    ->state(fn (Equipment $record) => static::serviceState($record)['label'])
                    ->color(fn (Equipment $record) => static::serviceState($record)['color']),
            ]),
            Section::make(__('sections.costs'))->columns(3)->schema([
                TextEntry::make('purchase_cost')->label(__('fields.purchase_cost'))->formatStateUsing(fn ($state) => InventorySchema::money($state))->placeholder('—'),
                TextEntry::make('maintenance_cost')->label(__('fields.maintenance_cost'))
                    ->state(fn (Equipment $record) => InventorySchema::money((string) $record->maintenance()->sum('total_cost'))),
                TextEntry::make('total_cost')->label(__('fields.total_cost_of_ownership'))
                    ->state(fn (Equipment $record) => InventorySchema::money(app(EquipmentLogbook::class)->totalCost($record))),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['type', 'farm'])->select('equipment.*')->selectRaw(
                '(SELECT COALESCE(SUM(m.total_cost), 0) FROM maintenance_logs m WHERE m.equipment_id = equipment.id) AS maintenance_cost'
            ))
            ->recordClasses('sf-stack-actions')
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))->searchable()->sortable()
                    ->description(fn (Equipment $record) => $record->code),
                TextColumn::make('type.name')->label(__('fields.equipment_type')),
                TextColumn::make('farm.name')->label(__('fields.farm'))->placeholder(__('fields.whole_organization')),
                TextColumn::make('status')->label(__('fields.status'))->badge(),
                TextColumn::make('current_hours')->label(__('fields.current_hours'))
                    ->formatStateUsing(fn ($state, Equipment $record) => $record->tracks_hours ? static::hours($state) : '—'),
                TextColumn::make('service_state')->label(__('fields.service_state'))->badge()
                    ->state(fn (Equipment $record) => static::serviceState($record)['label'])
                    ->color(fn (Equipment $record) => static::serviceState($record)['color']),
                TextColumn::make('maintenance_cost')->label(__('fields.maintenance_cost'))->wrap(false)
                    ->formatStateUsing(fn ($state) => InventorySchema::money($state)),
            ])
            ->filters([
                SelectFilter::make('equipment_type_id')->label(__('fields.equipment_type'))->options(fn () => static::typeOptions()),
                SelectFilter::make('farm_id')->label(__('fields.farm'))
                    ->relationship('farm', 'name', fn (Builder $query) => PanelFarms::limit($query, 'farms.id')),
                SelectFilter::make('status')->label(__('fields.status'))->options(EquipmentStatus::class),
                Filter::make('service_due')->label(__('fields.service_due_filter'))
                    ->query(fn (Builder $query) => $query->where('tracks_hours', true)->whereNotNull('service_interval_hours')
                        ->whereRaw('equipment.last_service_hours + equipment.service_interval_hours - equipment.current_hours <= equipment.remind_before_hours')),
            ])
            ->recordActions([ViewAction::make(), static::recordHoursAction(), EditAction::make()])
            ->defaultSort('name');
    }

    public static function getRelations(): array
    {
        return [RelationManagers\MaintenanceRelationManager::class, RelationManagers\ReadingsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListEquipment::route('/'),
            'create' => Pages\CreateEquipment::route('/create'),
            'view' => Pages\ViewEquipment::route('/{record}'),
            'edit' => Pages\EditEquipment::route('/{record}/edit'),
        ];
    }

    /** @return array<string, string> */
    public static function typeOptions(): array
    {
        return EquipmentType::query()->where('is_active', true)->orderBy('sort')->get()
            ->mapWithKeys(fn (EquipmentType $t) => [$t->id => $t->name])->all();
    }

    public static function hours(mixed $value): string
    {
        return Number::format((float) $value, maxPrecision: 1, locale: Locales::numbers()).' '.__('fields.hours_short');
    }

    /** @return array{label: string, color: string} */
    public static function serviceState(Equipment $record): array
    {
        $left = $record->hoursUntilService();

        return match (true) {
            $left === null => ['label' => '—', 'color' => 'gray'],
            $left <= 0 => ['label' => __('fields.service_overdue', ['hours' => Number::format(abs($left), maxPrecision: 1, locale: Locales::numbers())]), 'color' => 'danger'],
            $left <= (float) $record->remind_before_hours => ['label' => __('fields.service_due_in', ['hours' => Number::format($left, maxPrecision: 1, locale: Locales::numbers())]), 'color' => 'warning'],
            default => ['label' => __('fields.service_in', ['hours' => Number::format($left, maxPrecision: 1, locale: Locales::numbers())]), 'color' => 'success'],
        };
    }

    public static function recordHoursAction(): Action
    {
        return Action::make('recordHours')
            ->label(__('actions.record_hours'))
            ->icon(Heroicon::OutlinedClock)
            ->visible(fn (Equipment $record) => $record->tracks_hours && (auth()->user()?->can('log', $record) ?? false))
            ->schema(fn (Equipment $record) => [
                TextInput::make('hours')->label(__('fields.hour_meter'))->numeric()->required()
                    ->minValue((float) $record->current_hours)->helperText(__('fields.hour_meter_help', ['hours' => static::hours($record->current_hours)])),
                DateTimePicker::make('read_at')->label(__('fields.read_at'))->required()->default(fn () => now())
                    ->maxDate(fn () => LocalDay::clock(now()->addHour(), tenant()->timezone)),
                Textarea::make('notes')->label(__('fields.notes'))->maxLength(1000),
            ])
            ->action(function (Equipment $record, array $data, Action $action) {
                static::throughLogbook(fn () => app(EquipmentLogbook::class)->recordReading($record, $data));
                Notification::make()->success()->title(__('messages.equipment_hours_saved'))->send();
            });
    }

    public static function logMaintenanceAction(): Action
    {
        return Action::make('logMaintenance')
            ->label(__('actions.log_maintenance'))
            ->icon(Heroicon::OutlinedWrench)
            ->visible(fn (Equipment $record) => auth()->user()?->can('log', $record) ?? false)
            ->modalWidth('4xl')
            ->schema(fn (Equipment $record) => [
                Section::make()->columns(3)->schema([
                    Select::make('kind')->label(__('fields.maintenance_kind'))->options(MaintenanceKind::class)->required()
                        ->default(MaintenanceKind::Service->value)->live()
                        ->afterStateUpdated(fn ($set, $state) => $set('resets_service', $state === MaintenanceKind::Service->value)),
                    DatePicker::make('performed_on')->label(__('fields.performed_on'))->required()->default(fn () => tenant()->today())->maxDate(fn () => tenant()->today()),
                    TextInput::make('hours')->label(__('fields.hour_meter'))->numeric()->minValue(0)
                        ->visible($record->tracks_hours)->default((float) $record->current_hours),
                    Toggle::make('resets_service')->label(__('fields.resets_service'))->helperText(__('fields.resets_service_help'))
                        ->default(true)->visible($record->tracks_hours)->columnSpanFull(),
                    TextInput::make('performed_by')->label(__('fields.performed_by'))->maxLength(255),
                    TextInput::make('labor_cost')->label(__('fields.labor_cost'))->numeric()->minValue(0)->default(0)
                        ->suffix(fn () => __('billing.currencies.'.(tenant()?->currency ?? 'YER'))),
                    Textarea::make('description')->label(__('fields.description'))->maxLength(2000)->columnSpanFull(),
                ]),
                Repeater::make('parts')->label(__('fields.parts_used'))->helperText(__('fields.parts_used_help'))
                    ->defaultItems(0)->addActionLabel(__('actions.add_part'))->columns(4)
                    ->schema([
                        Select::make('item_id')->label(__('resources.inventory_item.singular'))->options(fn () => static::partOptions())
                            ->required()->searchable()->live()
                            ->afterStateUpdated(fn ($set, $state) => $set('unit', InventoryItem::query()->find($state)?->default_unit)),
                        Select::make('warehouse_id')->label(__('resources.warehouse.singular'))->required()
                            ->options(fn () => static::warehouseOptions($record)),
                        TextInput::make('quantity')->label(__('fields.quantity'))->numeric()->required()->gt(0),
                        Select::make('unit')->label(__('fields.unit'))->required()
                            ->options(fn (Get $get) => InventorySchema::units(InventoryItem::query()->find($get('item_id'))?->dimension->value)),
                    ]),
            ])
            ->action(function (Equipment $record, array $data) {
                $log = static::throughLogbook(fn () => app(EquipmentLogbook::class)->recordMaintenance($record, $data));
                Notification::make()->success()->title(__('messages.maintenance_saved'))
                    ->body(__('messages.maintenance_saved_body', ['cost' => InventorySchema::money($log->total_cost, $log->currency)]))->send();
            });
    }

    /** Ledger and logbook errors are shown under the modal's fields. */
    private static function throughLogbook(\Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($m, $k) => ['mountedActions.0.data.'.$k => $m])->all());
        }
    }

    /** @return array<string, string> */
    private static function partOptions(): array
    {
        return InventoryItem::query()->where('is_active', true)->where('type', '!=', ItemType::HarvestedCrop->value)
            ->orderBy('type')->orderBy('name')->get()
            ->mapWithKeys(fn (InventoryItem $i) => [$i->id => "{$i->name} · {$i->type->getLabel()}"])->all();
    }

    /** @return array<string, string> */
    private static function warehouseOptions(Equipment $equipment): array
    {
        return Warehouse::query()->where('is_active', true)
            ->when($equipment->farm_id, fn ($q) => $q->forFarm($equipment->farm_id))
            ->with('farm')->orderBy('name')->get()
            ->mapWithKeys(fn (Warehouse $w) => [$w->id => $w->farm ? "{$w->name} · {$w->farm->name}" : $w->name])->all();
    }
}

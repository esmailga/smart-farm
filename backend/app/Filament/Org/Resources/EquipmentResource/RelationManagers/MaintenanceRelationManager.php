<?php

namespace App\Filament\Org\Resources\EquipmentResource\RelationManagers;

use App\Domains\Equipment\Models\MaintenanceLog;
use App\Domains\Equipment\Models\MaintenancePart;
use App\Filament\Concerns\InventorySchema;
use App\Support\Localization\Locales;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Number;

/** Services, repairs and inspections, with the parts taken from stock. Logged with the header action. */
class MaintenanceRelationManager extends RelationManager
{
    protected static string $relationship = 'maintenance';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('resources.maintenance_log.plural');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel(__('resources.maintenance_log.singular'))
            ->pluralModelLabel(__('resources.maintenance_log.plural'))
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['parts.item', 'creator']))
            ->columns([
                TextColumn::make('performed_on')->label(__('fields.performed_on'))->date()->sortable(),
                TextColumn::make('kind')->label(__('fields.maintenance_kind'))->badge(),
                TextColumn::make('hours')->label(__('fields.hour_meter'))
                    ->formatStateUsing(fn ($state) => $state === null ? '' : Number::format((float) $state, maxPrecision: 1, locale: Locales::numbers())),
                IconColumn::make('resets_service')->label(__('fields.resets_service'))->boolean(),
                TextColumn::make('description')->label(__('fields.description'))->limit(60)->wrap()
                    ->description(fn (MaintenanceLog $record) => $record->performed_by),
                TextColumn::make('parts_list')->label(__('fields.parts_used'))->wrap()
                    ->state(fn (MaintenanceLog $record) => $record->parts->map(fn (MaintenancePart $p) => $p->item->name.' · '.InventorySchema::quantity($p->quantity, $p->unit))->implode(Locales::listSeparator())),
                TextColumn::make('total_cost')->label(__('fields.job_cost'))
                    ->formatStateUsing(fn ($state, MaintenanceLog $record) => InventorySchema::money($state, $record->currency))
                    ->description(fn (MaintenanceLog $record) => __('fields.labor_and_parts', [
                        'labor' => InventorySchema::money($record->labor_cost, $record->currency),
                        'parts' => InventorySchema::money($record->parts_cost, $record->currency),
                    ])),
            ])
            ->defaultSort('performed_on', 'desc');
    }
}

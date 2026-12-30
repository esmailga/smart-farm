<?php

namespace App\Filament\Admin\Resources\OrganizationResource\RelationManagers;

use App\Domains\Inventory\Enums\ItemType;
use App\Domains\Inventory\Models\InventoryItem;
use App\Filament\Admin\Resources\ClientInventoryResource;
use App\Filament\Concerns\CatalogueSchema;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Read-only list of an organization's stock items and on-hand totals. */
class InventoryItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'inventoryItems';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('resources.inventory_item.plural');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withoutGlobalScopes()->whereNull('deleted_at')->with('balances'))
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))->searchable(),
                TextColumn::make('type')->label(__('fields.item_type'))->badge(),
                TextColumn::make('on_hand')->label(__('fields.on_hand'))
                    ->state(fn (InventoryItem $record) => rtrim(rtrim(number_format((float) $record->balances->sum('quantity_base'), 2, '.', ''), '0'), '.').' '.$record->baseUnit()),
                CatalogueSchema::activeColumn(),
            ])
            ->filters([
                SelectFilter::make('type')->label(__('fields.item_type'))->options(ItemType::class),
            ])
            ->recordActions([
                Action::make('view')->label(__('actions.view'))->icon(Heroicon::OutlinedEye)
                    ->url(fn (InventoryItem $record) => ClientInventoryResource::getUrl('view', ['record' => $record])),
            ])
            ->defaultSort('updated_at', 'desc');
    }
}

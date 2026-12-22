<?php

namespace App\Filament\Org\Resources\EquipmentResource\RelationManagers;

use App\Domains\Equipment\Models\Equipment;
use App\Support\Localization\Locales;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Number;

class ReadingsRelationManager extends RelationManager
{
    protected static string $relationship = 'readings';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('resources.hour_reading.plural');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Equipment && $ownerRecord->tracks_hours && parent::canViewForRecord($ownerRecord, $pageClass);
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel(__('resources.hour_reading.singular'))
            ->pluralModelLabel(__('resources.hour_reading.plural'))
            ->columns([
                TextColumn::make('read_at')->label(__('fields.read_at'))->dateTime()->sortable(),
                TextColumn::make('hours')->label(__('fields.hour_meter'))
                    ->formatStateUsing(fn ($state) => Number::format((float) $state, maxPrecision: 1, locale: Locales::numbers())),
                TextColumn::make('creator.name')->label(__('fields.recorded_by')),
                TextColumn::make('notes')->label(__('fields.notes'))->limit(60),
            ])
            ->defaultSort('read_at', 'desc');
    }
}

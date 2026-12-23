<?php

namespace App\Filament\Org\Resources;

use App\Domains\Farms\Models\Season;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\SeasonResource\Pages;
use App\Support\Filament\PanelFarms;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class SeasonResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = Season::class;

    protected static string $translationKey = 'season';

    protected static ?string $navigationGroupKey = 'farms';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?int $navigationSort = 2;

    public static function getEloquentQuery(): Builder
    {
        return PanelFarms::limit(parent::getEloquentQuery(), 'seasons.farm_id');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('name')->label(__('fields.name'))->required()->maxLength(255),
            Select::make('farm_id')->label(__('fields.farm'))
                ->relationship('farm', 'name', fn (Builder $query) => PanelFarms::limit($query, 'farms.id'))
                ->placeholder(__('fields.all_farms'))
                ->helperText(__('fields.season_farm_help')),
            DatePicker::make('starts_on')->label(__('fields.starts_on'))->required(),
            DatePicker::make('ends_on')->label(__('fields.ends_on'))->required()->afterOrEqual('starts_on'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))->searchable()->sortable(),
                TextColumn::make('farm.name')->label(__('fields.farm'))->placeholder(__('fields.all_farms')),
                TextColumn::make('starts_on')->label(__('fields.starts_on'))->date()->sortable(),
                TextColumn::make('ends_on')->label(__('fields.ends_on'))->date()->sortable(),
            ])
            ->filters([
                SelectFilter::make('farm_id')->label(__('fields.farm'))->relationship('farm', 'name', fn (Builder $query) => PanelFarms::limit($query, 'farms.id')),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()])
            ->defaultSort('starts_on', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSeasons::route('/'),
            'create' => Pages\CreateSeason::route('/create'),
            'edit' => Pages\EditSeason::route('/{record}/edit'),
        ];
    }
}

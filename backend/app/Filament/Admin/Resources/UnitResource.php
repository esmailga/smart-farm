<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Reference\Enums\Dimension;
use App\Domains\Reference\Models\Unit;
use App\Filament\Admin\Resources\UnitResource\Pages;
use App\Filament\Concerns\TranslatableInputs;
use App\Filament\Concerns\TranslatedResource;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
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

/** Global units of measure (organization-specific units are managed by each organization later). */
class UnitResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = Unit::class;

    protected static string $translationKey = 'unit';

    protected static ?string $navigationGroupKey = 'catalogue';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereNull('organization_id');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('code')->label(__('fields.code'))->required()->maxLength(32)->alphaDash()
                ->unique(ignoreRecord: true, modifyRuleUsing: fn ($rule) => $rule->whereNull('organization_id')),
            Select::make('dimension')->label(__('fields.dimension'))->options(Dimension::class)->required(),
            TranslatableInputs::make('name')->columnSpanFull(),
            TranslatableInputs::make('symbol')->columnSpanFull(),
            TextInput::make('to_base_factor')->label(__('fields.to_base_factor'))->numeric()->required()
                ->helperText(__('fields.to_base_factor_help')),
            TextInput::make('to_base_offset')->label(__('fields.to_base_offset'))->numeric()->default(0)->required(),
            Toggle::make('is_base')->label(__('fields.is_base'))->disabled(),
            Toggle::make('is_adjustable')->label(__('fields.is_adjustable'))
                ->helperText(__('fields.is_adjustable_help')),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')->label(__('fields.code'))->searchable(),
                TextColumn::make('name')->label(__('fields.name')),
                TextColumn::make('symbol')->label(__('fields.symbol')),
                TextColumn::make('dimension')->label(__('fields.dimension'))->badge(),
                TextColumn::make('to_base_factor')->label(__('fields.to_base_factor')),
                IconColumn::make('is_base')->label(__('fields.is_base'))->boolean(),
                IconColumn::make('is_adjustable')->label(__('fields.is_adjustable'))->boolean(),
            ])
            ->filters([SelectFilter::make('dimension')->label(__('fields.dimension'))->options(Dimension::class)])
            ->recordActions([EditAction::make()])
            ->defaultSort('dimension');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUnits::route('/'),
            'create' => Pages\CreateUnit::route('/create'),
            'edit' => Pages\EditUnit::route('/{record}/edit'),
        ];
    }
}

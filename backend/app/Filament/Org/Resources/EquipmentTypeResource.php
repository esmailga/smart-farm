<?php

namespace App\Filament\Org\Resources;

use App\Domains\Equipment\Models\EquipmentType;
use App\Filament\Concerns\CatalogueSchema;
use App\Filament\Concerns\TranslatableInputs;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\EquipmentTypeResource\Pages;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** The platform's equipment types plus the organization's own. */
class EquipmentTypeResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = EquipmentType::class;

    protected static string $translationKey = 'equipment_type';

    protected static ?string $navigationGroupKey = 'equipment';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static ?int $navigationSort = 2;

    /** Platform types have no organization; visibility is handled by the model's scope. */
    protected static bool $isScopedToTenant = false;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TranslatableInputs::make('name')->columnSpanFull(),
            Toggle::make('tracks_hours')->label(__('fields.tracks_hours'))->helperText(__('fields.type_tracks_hours_help')),
            Toggle::make('is_active')->label(__('fields.is_active'))->default(true),
            TextInput::make('sort')->label(__('fields.sort'))->integer()->minValue(0)->default(0),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount('equipment'))
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))
                    ->searchable(query: fn (Builder $query, string $search) => $query->whereRaw('equipment_types.name::text ILIKE ?', ['%'.$search.'%'])),
                CatalogueSchema::sourceColumn(),
                IconColumn::make('tracks_hours')->label(__('fields.tracks_hours'))->boolean(),
                TextColumn::make('equipment_count')->label(__('resources.equipment.plural')),
                IconColumn::make('is_active')->label(__('fields.is_active'))->boolean(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()->visible(fn (EquipmentType $record) => $record->equipment_count === 0 && auth()->user()?->can('delete', $record)),
            ])
            ->defaultSort('sort');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListEquipmentTypes::route('/'),
            'create' => Pages\CreateEquipmentType::route('/create'),
            'edit' => Pages\EditEquipmentType::route('/{record}/edit'),
        ];
    }
}

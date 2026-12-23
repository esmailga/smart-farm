<?php

namespace App\Filament\Org\Resources;

use App\Domains\Farms\Models\Farm;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\FarmResource\Pages;
use App\Support\Filament\PanelFarms;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Unique;

class FarmResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = Farm::class;

    protected static string $translationKey = 'farm';

    protected static ?string $navigationGroupKey = 'farms';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMap;

    protected static ?int $navigationSort = 1;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereKey(PanelFarms::ids(withTrashed: true));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('sections.general'))->columns(2)->schema([
                TextInput::make('name')->label(__('fields.name'))->required()->maxLength(255),
                TextInput::make('code')->label(__('fields.code'))->maxLength(32)
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule) => $rule
                        ->where('organization_id', tenant()?->getTenantKey())
                        ->whereNull('deleted_at')),
                Select::make('timezone')->label(__('fields.timezone'))
                    ->options(fn () => array_combine(timezone_identifiers_list(), timezone_identifiers_list()))
                    ->searchable()->default('Asia/Aden')->required(),
                Toggle::make('is_active')->label(__('fields.is_active'))->default(true),
                Textarea::make('description')->label(__('fields.description'))->columnSpanFull(),
            ]),
            Section::make(__('sections.location'))->columns(2)->schema([
                TextInput::make('governorate')->label(__('fields.governorate'))->maxLength(255),
                TextInput::make('district')->label(__('fields.district'))->maxLength(255),
                Textarea::make('address')->label(__('fields.address'))->columnSpanFull(),
                TextInput::make('area_m2')->label(__('fields.area_m2'))->numeric()->minValue(0)
                    ->helperText(__('fields.area_m2_help')),
                TextInput::make('elevation_m')->label(__('fields.elevation_m'))->numeric(),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))->searchable()->sortable(),
                TextColumn::make('code')->label(__('fields.code'))->searchable()->toggleable(),
                TextColumn::make('governorate')->label(__('fields.governorate'))->toggleable(),
                TextColumn::make('area_m2')->label(__('fields.area_m2'))->numeric(2)->sortable(),
                IconColumn::make('is_active')->label(__('fields.is_active'))->boolean(),
                TextColumn::make('created_at')->label(__('fields.created_at'))->dateTime()->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label(__('fields.is_active')),
                TrashedFilter::make(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->defaultSort('name');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListFarms::route('/'),
            'create' => Pages\CreateFarm::route('/create'),
            'edit' => Pages\EditFarm::route('/{record}/edit'),
        ];
    }
}

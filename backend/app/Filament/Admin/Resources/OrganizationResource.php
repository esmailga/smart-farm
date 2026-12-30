<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Tenancy\Models\Organization;
use App\Filament\Admin\Resources\OrganizationResource\Pages;
use App\Filament\Admin\Resources\OrganizationResource\RelationManagers;
use App\Filament\Concerns\TranslatedResource;
use App\Support\Localization\Locales;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class OrganizationResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = Organization::class;

    protected static string $translationKey = 'organization';

    protected static ?string $navigationGroupKey = 'customers';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('name')->label(__('fields.name'))->required()->maxLength(255)
                ->live(onBlur: true)
                ->afterStateUpdated(function (?string $state, Set $set, string $operation): void {
                    if ($operation === 'create' && $state) {
                        $set('slug', Str::slug($state) ?: Str::lower(Str::random(8)));
                    }
                }),
            TextInput::make('slug')->label(__('fields.slug'))->required()->maxLength(255)
                ->alphaDash()->unique(ignoreRecord: true)
                ->helperText(__('fields.slug_help')),
            Select::make('default_locale')->label(__('fields.default_locale'))
                ->options(array_map(fn ($l) => $l['name'], Locales::SUPPORTED))->default('ar')->required(),
            Select::make('currency')->label(__('fields.currency'))
                ->options(fn () => __('billing.currencies'))->default('YER')->required(),
            TextInput::make('phone')->label(__('fields.phone'))->tel()->maxLength(32),
            TextInput::make('email')->label(__('fields.email'))->email()->maxLength(255),
            Textarea::make('address')->label(__('fields.address'))->columnSpanFull(),
            Toggle::make('is_active')->label(__('fields.is_active'))->default(true),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make()->columns(3)->schema([
                TextEntry::make('name')->label(__('fields.name')),
                TextEntry::make('slug')->label(__('fields.slug')),
                IconEntry::make('is_active')->label(__('fields.is_active'))->boolean(),
                TextEntry::make('currency')->label(__('fields.currency'))
                    ->formatStateUsing(fn (?string $state) => $state ? __('billing.currencies.'.$state) : '—'),
                TextEntry::make('phone')->label(__('fields.phone'))->placeholder('—'),
                TextEntry::make('email')->label(__('fields.email'))->placeholder('—'),
                TextEntry::make('address')->label(__('fields.address'))->placeholder('—')->columnSpanFull(),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))->searchable()->sortable(),
                TextColumn::make('slug')->label(__('fields.slug'))->searchable(),
                TextColumn::make('farms_count')->label(__('resources.farm.plural'))->counts('farms'),
                TextColumn::make('users_count')->label(__('resources.membership.plural'))->counts('users'),
                IconColumn::make('is_active')->label(__('fields.is_active'))->boolean(),
                TextColumn::make('created_at')->label(__('fields.created_at'))->dateTime()->sortable(),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label(__('fields.is_active')),
                TrashedFilter::make(),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()])
            ->defaultSort('created_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\ClientRecordsRelationManager::class,
            RelationManagers\SymptomsRelationManager::class,
            RelationManagers\HealthConditionsRelationManager::class,
            RelationManagers\HealthCasesRelationManager::class,
            RelationManagers\TasksRelationManager::class,
            RelationManagers\LabTestsRelationManager::class,
            RelationManagers\InventoryItemsRelationManager::class,
            RelationManagers\EquipmentRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOrganizations::route('/'),
            'create' => Pages\CreateOrganization::route('/create'),
            'view' => Pages\ViewOrganization::route('/{record}'),
            'edit' => Pages\EditOrganization::route('/{record}/edit'),
        ];
    }
}

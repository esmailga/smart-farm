<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\UserResource\Pages;
use App\Filament\Concerns\TranslatedResource;
use App\Models\User;
use App\Support\Localization\Locales;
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
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class UserResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = User::class;

    protected static string $translationKey = 'user';

    protected static ?string $navigationGroupKey = 'customers';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('name')->label(__('fields.name'))->required()->maxLength(255),
            TextInput::make('email')->label(__('fields.email'))->email()->required()->unique(ignoreRecord: true),
            TextInput::make('phone')->label(__('fields.phone'))->tel()->maxLength(32)->unique(ignoreRecord: true),
            Select::make('locale')->label(__('fields.language'))
                ->options(array_map(fn ($l) => $l['name'], Locales::SUPPORTED))->default('ar')->required(),
            TextInput::make('password')->label(__('fields.password'))->password()->revealable()
                ->required(fn (string $operation): bool => $operation === 'create')
                ->dehydrated(fn (?string $state): bool => filled($state))
                ->rule('min:8'),
            Toggle::make('is_active')->label(__('fields.is_active'))->default(true),
            Toggle::make('is_platform_admin')->label(__('fields.is_platform_admin'))
                ->helperText(__('fields.is_platform_admin_help')),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))->searchable()->sortable(),
                TextColumn::make('email')->label(__('fields.email'))->searchable(),
                TextColumn::make('phone')->label(__('fields.phone'))->searchable()->toggleable(),
                IconColumn::make('is_platform_admin')->label(__('fields.is_platform_admin'))->boolean(),
                IconColumn::make('is_active')->label(__('fields.is_active'))->boolean(),
                TextColumn::make('last_login_at')->label(__('fields.last_login_at'))->dateTime()->sortable()
                    ->placeholder(__('fields.never')),
            ])
            ->filters([
                TernaryFilter::make('is_platform_admin')->label(__('fields.is_platform_admin')),
                TernaryFilter::make('is_active')->label(__('fields.is_active')),
            ])
            ->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
        ];
    }
}

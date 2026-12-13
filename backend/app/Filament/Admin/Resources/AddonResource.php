<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Billing\Models\Addon;
use App\Filament\Admin\Resources\AddonResource\Pages;
use App\Filament\Concerns\PlanResourceSchema;
use App\Filament\Concerns\TranslatedResource;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

class AddonResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = Addon::class;

    protected static string $translationKey = 'addon';

    protected static ?string $navigationGroupKey = 'billing';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPuzzlePiece;

    public static function form(Schema $schema): Schema
    {
        return PlanResourceSchema::form($schema);
    }

    public static function table(Table $table): Table
    {
        return PlanResourceSchema::table($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAddons::route('/'),
            'create' => Pages\CreateAddon::route('/create'),
            'edit' => Pages\EditAddon::route('/{record}/edit'),
        ];
    }
}

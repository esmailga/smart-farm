<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Billing\Models\Package;
use App\Filament\Admin\Resources\PackageResource\Pages;
use App\Filament\Concerns\PlanResourceSchema;
use App\Filament\Concerns\TranslatedResource;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

class PackageResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = Package::class;

    protected static string $translationKey = 'package';

    protected static ?string $navigationGroupKey = 'billing';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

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
            'index' => Pages\ListPackages::route('/'),
            'create' => Pages\CreatePackage::route('/create'),
            'edit' => Pages\EditPackage::route('/{record}/edit'),
        ];
    }
}

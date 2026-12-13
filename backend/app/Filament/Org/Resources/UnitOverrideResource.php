<?php

namespace App\Filament\Org\Resources;

use App\Domains\Reference\Models\UnitOverride;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Concerns\UnitOverrideForm;
use App\Filament\Org\Resources\UnitOverrideResource\Pages;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/** Sizes of local units (e.g. libnah) for this organization or one of its farms. */
class UnitOverrideResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = UnitOverride::class;

    protected static string $translationKey = 'unit_override';

    protected static ?string $navigationGroupKey = 'farms';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static ?int $navigationSort = 3;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            UnitOverrideForm::unitSelect(),
            UnitOverrideForm::farmSelect(fn () => Filament::getTenant()?->getKey()),
            UnitOverrideForm::valueInput(),
            UnitOverrideForm::notes(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return UnitOverrideForm::table($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUnitOverrides::route('/'),
            'create' => Pages\CreateUnitOverride::route('/create'),
            'edit' => Pages\EditUnitOverride::route('/{record}/edit'),
        ];
    }
}

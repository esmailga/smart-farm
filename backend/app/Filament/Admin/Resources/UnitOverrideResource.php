<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Reference\Models\UnitOverride;
use App\Filament\Admin\Resources\UnitOverrideResource\Pages;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Concerns\UnitOverrideForm;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/**
 * Platform admin view of local unit sizes for any organization or farm.
 * The global default is edited on the unit itself (Units of measure).
 */
class UnitOverrideResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = UnitOverride::class;

    protected static string $translationKey = 'unit_override';

    protected static ?string $navigationGroupKey = 'catalogue';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsVertical;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            Select::make('organization_id')->label(__('resources.organization.singular'))
                ->relationship('organization', 'name')->searchable()->preload()->required()->live()
                ->afterStateUpdated(fn (Set $set) => $set('farm_id', null)),
            UnitOverrideForm::unitSelect(),
            UnitOverrideForm::farmSelect(fn (Get $get) => $get('organization_id')),
            UnitOverrideForm::valueInput(),
            UnitOverrideForm::notes(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return UnitOverrideForm::table($table, withOrganization: true);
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

<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Blueprints\Models\PlanBlueprint;
use App\Domains\Irrigation\Enums\IrrigationMethod;
use App\Filament\Admin\Resources\IrrigationBlueprintResource\Pages;
use App\Filament\Concerns\BlueprintSchema;
use App\Filament\Concerns\CalendarSchema;
use App\Filament\Concerns\TranslatableInputs;
use App\Filament\Concerns\TranslatedResource;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Irrigation plans the platform offers clients to start from. */
class IrrigationBlueprintResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = PlanBlueprint::class;

    protected static string $translationKey = 'irrigation_blueprint';

    protected static ?string $navigationGroupKey = 'catalogue';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCloud;

    protected static ?int $navigationSort = 4;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('kind', BlueprintKind::Irrigation);
    }

    public static function form(Schema $schema): Schema
    {
        return BlueprintSchema::form($schema, [
            Select::make('growth_stage_id')->label(__('fields.growth_stage'))->placeholder(__('fields.all_year'))
                ->options(fn (Get $get) => CalendarSchema::stages($get('../../crop_id'))),
            Select::make('method')->label(__('fields.irrigation_method'))->options(IrrigationMethod::class)->required()->live()
                ->rule(BlueprintSchema::oneLinePerStage())->columnSpan(2),
            TextInput::make('every_days')->label(__('fields.every_days'))->numeric()->integer()->minValue(1)->maxValue(365)
                ->required(fn (Get $get) => ! self::rainFed($get))->hidden(fn (Get $get) => self::rainFed($get)),
            TextInput::make('litres_per_tree')->label(__('fields.litres_per_tree'))->numeric()->minValue(0)->maxValue(100000)
                ->hidden(fn (Get $get) => self::rainFed($get)),
            TextInput::make('litres_per_m2')->label(__('fields.litres_per_m2'))->helperText(__('fields.litres_per_m2_help'))->numeric()->minValue(0)->maxValue(10000)
                ->hidden(fn (Get $get) => self::rainFed($get)),
            TextInput::make('hours')->label(__('fields.watering_hours'))->numeric()->minValue(0)->maxValue(240)
                ->hidden(fn (Get $get) => self::rainFed($get)),
            ...BlueprintSchema::ages(),
            TranslatableInputs::make('notes', required: false, textarea: true)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return BlueprintSchema::table($table);
    }

    private static function rainFed(Get $get): bool
    {
        $method = $get('method');

        return ($method instanceof IrrigationMethod ? $method : IrrigationMethod::tryFrom((string) $method)) === IrrigationMethod::RainFed;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListIrrigationBlueprints::route('/'),
            'create' => Pages\CreateIrrigationBlueprint::route('/create'),
            'edit' => Pages\EditIrrigationBlueprint::route('/{record}/edit'),
        ];
    }
}

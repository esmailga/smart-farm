<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Blueprints\Enums\DoseBasis;
use App\Domains\Blueprints\Models\PlanBlueprint;
use App\Domains\Fertilization\Enums\ApplicationMethod;
use App\Domains\Reference\Enums\Dimension;
use App\Filament\Admin\Resources\FertilizationBlueprintResource\Pages;
use App\Filament\Concerns\BlueprintSchema;
use App\Filament\Concerns\CalendarSchema;
use App\Filament\Concerns\InventorySchema;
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

/** Fertilization plans the platform offers clients to start from, with doses per tree or per hectare. */
class FertilizationBlueprintResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = PlanBlueprint::class;

    protected static string $translationKey = 'fertilization_blueprint';

    protected static ?string $navigationGroupKey = 'catalogue';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBeaker;

    protected static ?int $navigationSort = 3;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('kind', BlueprintKind::Fertilization);
    }

    public static function form(Schema $schema): Schema
    {
        return BlueprintSchema::form($schema, [
            TranslatableInputs::make('product')->columnSpanFull(),
            Select::make('method')->label(__('fields.application_method'))->options(ApplicationMethod::class)->required(),
            Select::make('growth_stage_id')->label(__('fields.growth_stage'))->placeholder(__('fields.no_stage'))->columnSpan(2)
                ->options(fn (Get $get) => CalendarSchema::stages($get('../../crop_id'))),
            TextInput::make('quantity')->label(__('fields.quantity'))->numeric()->required()->minValue(0.000001),
            Select::make('unit')->label(__('fields.unit'))->required()
                ->options(fn () => InventorySchema::units(Dimension::Mass->value) + InventorySchema::units(Dimension::Volume->value)),
            Select::make('basis')->label(__('fields.dose_basis'))->options(DoseBasis::class)->required()->default(DoseBasis::PerTree->value),
            TextInput::make('every_days')->label(__('fields.repeat_every'))->helperText(__('fields.repeat_every_help'))->placeholder(__('fields.repeat_once'))
                ->integer()->minValue(1)->maxValue(365),
            ...BlueprintSchema::ages(),
            TranslatableInputs::make('timing', required: false)->columnSpanFull(),
            TranslatableInputs::make('notes', required: false, textarea: true)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return BlueprintSchema::table($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListFertilizationBlueprints::route('/'),
            'create' => Pages\CreateFertilizationBlueprint::route('/create'),
            'edit' => Pages\EditFertilizationBlueprint::route('/{record}/edit'),
        ];
    }
}

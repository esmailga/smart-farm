<?php

namespace App\Filament\Org\Resources;

use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Services\SalinityAdvice;
use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Season;
use App\Domains\Irrigation\Enums\IrrigationMethod;
use App\Domains\Irrigation\Models\IrrigationAsset;
use App\Domains\Irrigation\Models\IrrigationPlan;
use App\Filament\Concerns\BlueprintSchema;
use App\Filament\Concerns\CalendarSchema;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\IrrigationPlanResource\Pages;
use App\Models\User;
use App\Support\Filament\Lines;
use App\Support\Filament\PanelFarms;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Irrigation plans: for a crop on a farm (optionally one variety, one area and one season),
 * each line says how the trees are watered in a growth stage, how often, how much and from
 * which source. The most specific plan applies to a tree.
 */
class IrrigationPlanResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = IrrigationPlan::class;

    protected static string $translationKey = 'irrigation_plan';

    protected static ?string $navigationGroupKey = 'operations';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCloud;

    protected static ?int $navigationSort = 2;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereIn('farm_id', array_keys(static::visibleFarms()));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            static::salinityAdvice(),
            Section::make(__('sections.plan'))->columns(2)->columnSpanFull()->schema([
                TextInput::make('name')->label(__('fields.name'))->required()->maxLength(255),
                Select::make('farm_id')->label(__('fields.farm'))->options(fn () => static::manageableFarms())->required()->live()
                    ->in(fn () => array_keys(static::manageableFarms()))->disabledOn('edit')
                    ->afterStateUpdated(fn ($set) => $set('season_id', null)),
                Select::make('crop_id')->label(__('fields.crop'))->options(fn () => CalendarSchema::crops())->required()->searchable()->live()
                    ->afterStateUpdated(fn ($set) => $set('crop_variety_id', null)),
                Select::make('crop_variety_id')->label(__('fields.variety'))->placeholder(__('fields.calendar_all_varieties'))
                    ->options(fn (Get $get) => CalendarSchema::varieties($get('crop_id'))),
                Select::make('land_unit_id')->label(__('fields.section'))->placeholder(__('fields.all_areas'))
                    ->options(fn (Get $get) => FertilizationPlanResource::sections($get('farm_id')))
                    ->helperText(__('fields.irrigation_area_help')),
                Select::make('season_id')->label(__('fields.season'))->placeholder(__('fields.any_season'))
                    ->options(fn (Get $get) => $get('farm_id') ? Season::query()->where(fn ($q) => $q->where('farm_id', $get('farm_id'))->orWhereNull('farm_id'))
                        ->orderByDesc('starts_on')->pluck('name', 'id')->all() : []),
                Toggle::make('is_active')->label(__('fields.is_active'))->default(true)->inline(false),
                Toggle::make('auto_tasks')->label(__('fields.auto_tasks'))->default(true)->inline(false)
                    ->helperText(__('fields.irrigation_auto_tasks_help')),
                Textarea::make('notes')->label(__('fields.notes'))->maxLength(5000)->columnSpanFull(),
            ]),
            Repeater::make('lines')->relationship()->label(__('fields.plan_lines'))->columnSpanFull()
                ->orderColumn('sort')->defaultItems(1)->addActionLabel(__('actions.add_plan_line'))->columns(3)
                ->itemLabel(fn (array $state) => isset($state['method']) ? IrrigationMethod::tryFrom((string) ($state['method'] instanceof IrrigationMethod ? $state['method']->value : $state['method']))?->getLabel() : null)
                ->schema([
                    Select::make('growth_stage_id')->label(__('fields.growth_stage'))->placeholder(__('fields.all_year'))
                        ->options(fn (Get $get) => CalendarSchema::stages($get('../../crop_id'))),
                    Select::make('method')->label(__('fields.irrigation_method'))->options(IrrigationMethod::class)->required()->live()
                        ->rule(BlueprintSchema::oneLinePerStage()),
                    Select::make('irrigation_asset_id')->label(__('fields.water_source'))->placeholder('—')
                        ->options(fn (Get $get) => static::sources($get('../../farm_id'))),
                    TextInput::make('every_days')->label(__('fields.every_days'))->numeric()->integer()->minValue(1)->maxValue(365)
                        ->required(fn (Get $get) => static::method($get('method')) !== IrrigationMethod::RainFed)
                        ->hidden(fn (Get $get) => static::method($get('method')) === IrrigationMethod::RainFed),
                    TextInput::make('litres_per_tree')->label(__('fields.litres_per_tree'))->numeric()->minValue(0)->maxValue(100000)
                        ->hidden(fn (Get $get) => static::method($get('method')) === IrrigationMethod::RainFed),
                    TextInput::make('litres_per_m2')->label(__('fields.litres_per_m2'))->helperText(__('fields.litres_per_m2_help'))->numeric()->minValue(0)->maxValue(10000)
                        ->hidden(fn (Get $get) => static::method($get('method')) === IrrigationMethod::RainFed),
                    TextInput::make('hours')->label(__('fields.watering_hours'))->numeric()->minValue(0)->maxValue(240)
                        ->hidden(fn (Get $get) => static::method($get('method')) === IrrigationMethod::RainFed),
                    ...BlueprintSchema::ages(),
                    Textarea::make('notes')->label(__('fields.notes'))->rows(2)->maxLength(2000)->columnSpanFull(),
                ]),
        ]);
    }

    /** Salt in the latest soil and water tests, with the Engineer or Doctor add-on, for people who see the farm's tests. */
    public static function salinityAdvice(): Callout
    {
        $advice = function (?IrrigationPlan $record): array {
            $farm = $record?->farm;
            $entitlements = app(Entitlements::class);

            return $farm !== null && Gate::allows('viewFarm', [LabTest::class, $farm])
                && ($entitlements->enabled($farm, FeatureCode::AgriEngineer) || $entitlements->enabled($farm, FeatureCode::AgriDoctor))
                ? app(SalinityAdvice::class)->forPlan($record) : [];
        };

        return Callout::make(__('sections.salinity_advice'))->warning()->columnSpanFull()->key('salinity_advice')
            ->visible(fn (?IrrigationPlan $record) => $advice($record) !== [])
            ->description(fn (?IrrigationPlan $record) => Lines::html($advice($record)));
    }

    public static function table(Table $table): Table
    {
        $crops = CalendarSchema::crops();

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['farm', 'variety', 'landUnit', 'season'])->withCount('lines'))
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))->searchable()
                    ->description(fn (IrrigationPlan $record) => $record->farm?->name),
                TextColumn::make('crop_id')->label(__('fields.crop'))->formatStateUsing(fn (?string $state) => $crops[$state] ?? '')
                    ->description(fn (IrrigationPlan $record) => $record->crop_variety_id ? (string) $record->variety?->name : null),
                TextColumn::make('land_unit_id')->label(__('fields.section'))
                    ->state(fn (IrrigationPlan $record) => $record->landUnit?->name ?? __('fields.all_areas')),
                TextColumn::make('season.name')->label(__('fields.season'))->placeholder(__('fields.any_season')),
                TextColumn::make('lines_count')->label(__('fields.plan_lines')),
                IconColumn::make('is_active')->label(__('fields.is_active'))->boolean(),
            ])
            ->filters([
                SelectFilter::make('farm_id')->label(__('fields.farm'))->options(fn () => static::visibleFarms()),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()])
            ->defaultSort('created_at', 'desc');
    }

    /** Each farm can turn automatic watering tasks off. */
    public static function taskSettingsAction(): Action
    {
        return Action::make('watering_tasks')->label(__('actions.watering_task_settings'))->icon(Heroicon::OutlinedCog6Tooth)->color('gray')
            ->visible(fn () => static::manageableFarms() !== [])
            ->fillForm(function (): array {
                $farmId = array_key_first(static::manageableFarms());

                return ['farm_id' => $farmId, 'irrigation_tasks' => (bool) Farm::query()->find($farmId)?->irrigation_tasks];
            })
            ->schema([
                Select::make('farm_id')->label(__('fields.farm'))->options(fn () => static::manageableFarms())->required()->live()
                    ->in(fn () => array_keys(static::manageableFarms()))
                    ->afterStateUpdated(fn ($state, $set) => $set('irrigation_tasks', (bool) Farm::query()->find($state)?->irrigation_tasks)),
                Toggle::make('irrigation_tasks')->label(__('fields.irrigation_tasks'))->helperText(__('fields.irrigation_tasks_help')),
            ])
            ->action(function (array $data): void {
                abort_unless(array_key_exists($data['farm_id'], static::manageableFarms()), 403);
                Farm::query()->findOrFail($data['farm_id'])->update(['irrigation_tasks' => (bool) ($data['irrigation_tasks'] ?? false)]);
                Notification::make()->success()->title(__('messages.saved'))->send();
            });
    }

    private static function method(mixed $value): ?IrrigationMethod
    {
        return $value instanceof IrrigationMethod ? $value : IrrigationMethod::tryFrom((string) $value);
    }

    /** @return array<string, string> wells, pumps and tanks on a farm */
    public static function sources(?string $farmId): array
    {
        return $farmId ? IrrigationAsset::query()->where('farm_id', $farmId)->whereIn('type', ['well', 'pump', 'tank'])
            ->orderBy('name')->pluck('name', 'id')->all() : [];
    }

    /** @return array<string, string> farms whose irrigation plans the person sees */
    public static function visibleFarms(): array
    {
        $user = auth()->user();

        return $user instanceof User ? Farm::query()->orderBy('name')->get()
            ->filter(fn (Farm $farm) => Gate::forUser($user)->allows('viewFarm', [IrrigationPlan::class, $farm]) && PanelFarms::includes($farm))
            ->mapWithKeys(fn (Farm $farm) => [$farm->id => $farm->name])->all() : [];
    }

    /** @return array<string, string> */
    public static function manageableFarms(): array
    {
        $user = auth()->user();

        return $user instanceof User ? Farm::query()->orderBy('name')->get()
            ->filter(fn (Farm $farm) => Gate::forUser($user)->allows('manageFarm', [IrrigationPlan::class, $farm]) && PanelFarms::includes($farm))
            ->mapWithKeys(fn (Farm $farm) => [$farm->id => $farm->name])->all() : [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListIrrigationPlans::route('/'),
            'create' => Pages\CreateIrrigationPlan::route('/create'),
            'edit' => Pages\EditIrrigationPlan::route('/{record}/edit'),
        ];
    }
}

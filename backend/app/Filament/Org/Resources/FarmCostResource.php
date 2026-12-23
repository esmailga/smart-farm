<?php

namespace App\Filament\Org\Resources;

use App\Domains\Analytics\Enums\CostCategory;
use App\Domains\Analytics\Models\FarmCost;
use App\Domains\Farms\Models\Farm;
use App\Filament\Concerns\InventorySchema;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\FarmCostResource\Pages;
use App\Models\User;
use App\Support\Filament\PanelFarms;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/** Costs entered by hand: wages, water, diesel, rent. Everything else comes from other records. */
class FarmCostResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = FarmCost::class;

    protected static string $translationKey = 'farm_cost';

    protected static ?string $navigationGroupKey = 'money';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?int $navigationSort = 1;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereIn('farm_id', array_keys(static::visibleFarms()));
    }

    public static function form(Schema $schema): Schema
    {
        $farms = static::manageableFarms();

        return $schema->columns(2)->components([
            Callout::make(__('sections.costs_counted'))->description(__('sections.costs_counted_help'))->info()->columnSpanFull(),
            Section::make(__('sections.cost'))->columns(2)->columnSpanFull()->schema([
                Select::make('farm_id')->label(__('fields.farm'))->options($farms)->required()->live()
                    ->default(count($farms) === 1 ? array_key_first($farms) : null)
                    ->in(array_keys($farms))->disabledOn('edit')
                    ->afterStateUpdated(fn ($set) => $set('land_unit_id', null)),
                Select::make('category')->label(__('fields.cost_category'))->options(CostCategory::manual())->required()
                    ->in(array_keys(CostCategory::manual())),
                TextInput::make('amount')->label(__('fields.amount'))->required()->numeric()->minValue(0.01)->maxValue(999999999999)
                    ->suffix(fn (?FarmCost $record) => __('billing.currencies.'.($record->currency ?? tenant()?->currency ?? 'YER'))),
                Select::make('land_unit_id')->label(__('fields.section'))->placeholder(__('fields.whole_farm'))->searchable()
                    ->options(fn (Get $get) => FertilizationPlanResource::sections($get('farm_id')))
                    ->in(fn (Get $get) => array_keys(FertilizationPlanResource::sections($get('farm_id'))))
                    ->helperText(__('fields.cost_area_help')),
                DatePicker::make('spent_on')->label(__('fields.spent_on'))->required()->default(fn () => tenant()->today()->toDateString())->maxDate(now()->addYear()),
                DatePicker::make('covers_until')->label(__('fields.covers_until'))->helperText(__('fields.covers_until_help'))
                    ->afterOrEqual('spent_on')
                    // Longer than ten years is a typing mistake.
                    ->maxDate(now()->addYears(10)),
                Textarea::make('notes')->label(__('fields.notes'))->maxLength(5000)->columnSpanFull(),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['farm', 'landUnit']))
            ->columns([
                TextColumn::make('spent_on')->label(__('fields.spent_on'))->date()->sortable()
                    ->description(fn (FarmCost $record) => $record->covers_until ? '← '.$record->covers_until->translatedFormat('j M Y') : null),
                TextColumn::make('category')->label(__('fields.cost_category'))->badge()->color('gray'),
                TextColumn::make('amount')->label(__('fields.amount'))->sortable()
                    ->formatStateUsing(fn (string $state, FarmCost $record) => InventorySchema::money($state, $record->currency))
                    ->summarize(Sum::make()->label(__('fields.cost_total'))->formatStateUsing(fn ($state) => InventorySchema::money($state ?? 0, tenant()?->currency ?? 'YER'))),
                TextColumn::make('land_unit_id')->label(__('fields.section'))
                    ->state(fn (FarmCost $record) => $record->landUnit?->name ?? __('fields.whole_farm'))
                    ->description(fn (FarmCost $record) => $record->farm?->name),
                TextColumn::make('notes')->label(__('fields.notes'))->limit(60)->toggleable(),
            ])
            ->filters([
                SelectFilter::make('farm_id')->label(__('fields.farm'))->options(fn () => static::visibleFarms()),
                SelectFilter::make('category')->label(__('fields.cost_category'))->options(CostCategory::manual()),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()])
            ->defaultSort('spent_on', 'desc');
    }

    /** @return array<string, string> */
    public static function visibleFarms(): array
    {
        return static::farms('viewFarm');
    }

    /** @return array<string, string> */
    public static function manageableFarms(): array
    {
        return static::farms('manageFarm');
    }

    /** @return array<string, string> */
    private static function farms(string $ability): array
    {
        $user = auth()->user();

        return $user instanceof User ? Farm::query()->orderBy('name')->get()
            ->filter(fn (Farm $farm) => Gate::forUser($user)->allows($ability, [FarmCost::class, $farm]) && PanelFarms::includes($farm))
            ->mapWithKeys(fn (Farm $farm) => [$farm->id => $farm->name])->all() : [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListFarmCosts::route('/'),
            'create' => Pages\CreateFarmCost::route('/create'),
            'edit' => Pages\EditFarmCost::route('/{record}/edit'),
        ];
    }
}

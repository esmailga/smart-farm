<?php

namespace App\Filament\Admin\Pages;

use App\Domains\Analytics\Services\BenchmarkSettings;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * Platform-wide configuration defining which farms are considered "in similar conditions"
 * when computing cross-organization benchmarks for the Advanced Analytics add-on.
 *
 * @property-read Schema $form
 */
class SimilarConditionsPage extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $slug = 'similar-conditions';

    protected string $view = 'filament.pages.similar-conditions';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static ?int $navigationSort = 1;

    /** @var array<string, mixed> */
    public array $data = [];

    public static function getNavigationGroup(): ?string
    {
        return __('resources.groups.analytics');
    }

    public static function getNavigationLabel(): string
    {
        return __('benchmarks.settings.title');
    }

    public function getTitle(): string
    {
        return __('benchmarks.settings.title');
    }

    public function mount(): void
    {
        $this->form->fill(app(BenchmarkSettings::class)->all());
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make(__('benchmarks.settings.general'))->description(__('benchmarks.settings.general_help'))->columns(2)->schema([
                Toggle::make('enabled')->label(__('benchmarks.settings.enabled'))->helperText(__('benchmarks.settings.enabled_help')),
                Toggle::make('exclude_same_organization')->label(__('benchmarks.settings.exclude_same_org'))->helperText(__('benchmarks.settings.exclude_same_org_help')),
                TextInput::make('min_farms')->label(__('benchmarks.settings.min_farms'))->numeric()->integer()->minValue(1)->maxValue(100)->required()
                    ->helperText(__('benchmarks.settings.min_farms_help')),
                TextInput::make('window_years')->label(__('benchmarks.settings.window_years'))->numeric()->integer()->minValue(0)->maxValue(5)->required()
                    ->helperText(__('benchmarks.settings.window_years_help')),
                Select::make('missing_data_policy')->label(__('benchmarks.settings.missing_data_policy'))->required()
                    ->options([
                        BenchmarkSettings::MISSING_SKIP => __('benchmarks.settings.missing_skip'),
                        BenchmarkSettings::MISSING_EXCLUDE => __('benchmarks.settings.missing_exclude'),
                    ])
                    ->helperText(__('benchmarks.settings.missing_data_policy_help'))
                    ->columnSpanFull(),
            ]),
            Section::make(__('benchmarks.settings.geography'))->columns(2)->schema([
                Toggle::make('match_governorate')->label(__('benchmarks.settings.match_governorate')),
                Toggle::make('match_district')->label(__('benchmarks.settings.match_district')),
                TextInput::make('max_distance_km')->label(__('benchmarks.settings.max_distance_km'))->numeric()->minValue(1)->maxValue(5000)
                    ->placeholder(__('benchmarks.settings.any'))->helperText(__('benchmarks.settings.max_distance_help')),
                TextInput::make('elevation_tolerance_m')->label(__('benchmarks.settings.elevation_tolerance_m'))->numeric()->integer()->minValue(10)->maxValue(5000)
                    ->placeholder(__('benchmarks.settings.any'))->helperText(__('benchmarks.settings.elevation_help')),
                TextInput::make('area_tolerance_pct')->label(__('benchmarks.settings.area_tolerance_pct'))->numeric()->integer()->minValue(5)->maxValue(500)
                    ->placeholder(__('benchmarks.settings.any'))->helperText(__('benchmarks.settings.area_help')),
            ]),
            Section::make(__('benchmarks.settings.agronomy'))->columns(3)->schema([
                Toggle::make('match_crop')->label(__('benchmarks.settings.match_crop'))->helperText(__('benchmarks.settings.match_crop_help')),
                Toggle::make('match_variety')->label(__('benchmarks.settings.match_variety')),
                Toggle::make('match_irrigation_method')->label(__('benchmarks.settings.match_irrigation_method')),
            ]),
            Section::make(__('benchmarks.settings.climate'))->columns(3)->schema([
                TextInput::make('rain_tolerance_pct')->label(__('benchmarks.settings.rain_tolerance_pct'))->numeric()->integer()->minValue(5)->maxValue(500)
                    ->placeholder(__('benchmarks.settings.any')),
                TextInput::make('gdd_tolerance_pct')->label(__('benchmarks.settings.gdd_tolerance_pct'))->numeric()->integer()->minValue(5)->maxValue(500)
                    ->placeholder(__('benchmarks.settings.any')),
                TextInput::make('temp_tolerance_c')->label(__('benchmarks.settings.temp_tolerance_c'))->numeric()->minValue(0.5)->maxValue(20)
                    ->placeholder(__('benchmarks.settings.any')),
            ]),
            Section::make(__('benchmarks.settings.soil'))->columns(3)->schema([
                Toggle::make('match_soil_texture')->label(__('benchmarks.settings.match_soil_texture')),
                TextInput::make('soil_ph_tolerance')->label(__('benchmarks.settings.soil_ph_tolerance'))->numeric()->minValue(0.1)->maxValue(5)
                    ->placeholder(__('benchmarks.settings.any')),
                TextInput::make('soil_ec_tolerance')->label(__('benchmarks.settings.soil_ec_tolerance'))->numeric()->minValue(0.1)->maxValue(20)
                    ->placeholder(__('benchmarks.settings.any')),
            ]),
        ]);
    }

    public function save(): void
    {
        app(BenchmarkSettings::class)->save($this->form->getState());
        Notification::make()->success()->title(__('benchmarks.settings.saved'))->send();
    }
}

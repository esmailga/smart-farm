<?php

namespace App\Filament\Org\Resources;

use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Services\GeoJson;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\FarmResource\Pages;
use App\Http\Presenters\MapPresenter;
use App\Support\Filament\PanelFarms;
use BackedEnum;
use Closure;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rules\Unique;

class FarmResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = Farm::class;

    protected static string $translationKey = 'farm';

    protected static ?string $navigationGroupKey = 'farms';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMap;

    protected static ?int $navigationSort = 1;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereKey(PanelFarms::ids(withTrashed: true));
    }

    /** Only users who can create farms based on the permission matrix may fix or lock the farm map. */
    public static function canConfigureMap(?Farm $record = null): bool
    {
        return $record instanceof Farm
            ? Gate::allows('lockMap', $record)
            : Gate::allows('create', Farm::class);
    }

    /**
     * Converts virtual latitude/longitude inputs into the PostGIS point and enforces map-lock permissions.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function prepareMapData(array $data, ?Farm $record = null): array
    {
        $lat = $data['latitude'] ?? null;
        $lng = $data['longitude'] ?? null;
        $zoom = $data['map_zoom'] ?? null;
        unset($data['latitude'], $data['longitude']);

        if (! self::canConfigureMap($record)) {
            unset($data['location'], $data['map_locked'], $data['map_zoom']);

            return $data;
        }

        $locked = (bool) ($data['map_locked'] ?? false);

        // Keep coordinates untouched while an already-locked farm stays locked.
        if ($record instanceof Farm && $record->map_locked && $locked) {
            unset($data['location'], $data['map_zoom']);
            $data['map_locked'] = true;

            return $data;
        }

        $hasLat = $lat !== null && $lat !== '';
        $hasLng = $lng !== null && $lng !== '';

        if ($hasLat && $hasLng) {
            $data['location'] = app(GeoJson::class)->point((float) $lng, (float) $lat);
        } elseif (! $hasLat && ! $hasLng) {
            $data['location'] = null;
        }

        $data['map_zoom'] = ($zoom !== null && $zoom !== '')
            ? max(6, min(20, (int) $zoom))
            : ($record?->map_zoom ?? (int) config('map.default_farm_zoom', 17));
        $data['map_locked'] = $locked;

        return $data;
    }

    /** @return array<string, mixed> */
    public static function mapPickerConfig(?Farm $record): array
    {
        $presenter = app(MapPresenter::class);
        $locale = app()->getLocale();

        return [
            'basemap' => config('map.basemap'),
            'default_center' => config('map.default_center'),
            'default_zoom' => config('map.default_zoom'),
            'default_farm_zoom' => (int) config('map.default_farm_zoom', 17),
            'geocode_url' => route('geocode'),
            'can_edit' => self::canConfigureMap($record),
            'locale' => $locale,
            'dir' => $locale === 'ar' ? 'rtl' : 'ltr',
            'initial' => [
                'latitude' => $record?->location ? round($record->location->getLatitude(), 6) : null,
                'longitude' => $record?->location ? round($record->location->getLongitude(), 6) : null,
                'map_zoom' => $record?->map_zoom ?? (int) config('map.default_farm_zoom', 17),
                'map_locked' => (bool) ($record?->map_locked ?? false),
                'outline' => $record?->boundary ? $presenter->geometry($record->boundary) : null,
                'lock_bounds' => $record?->map_locked ? $presenter->lockBounds($record) : null,
                'lock_min_zoom' => $record?->map_locked ? $presenter->lockMinZoom($record) : null,
            ],
            'translations' => trans('web'),
        ];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('sections.general'))->columns(2)->schema([
                TextInput::make('name')->label(__('fields.name'))->required()->maxLength(255),
                TextInput::make('code')->label(__('fields.code'))->maxLength(32)
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule) => $rule
                        ->where('organization_id', tenant()?->getTenantKey())
                        ->whereNull('deleted_at')),
                Select::make('timezone')->label(__('fields.timezone'))
                    ->options(fn () => array_combine(timezone_identifiers_list(), timezone_identifiers_list()))
                    ->searchable()->default('Asia/Aden')->required(),
                Toggle::make('is_active')->label(__('fields.is_active'))->default(true),
                Textarea::make('description')->label(__('fields.description'))->columnSpanFull(),
            ]),
            Section::make(__('sections.location'))->columns(2)->schema([
                TextInput::make('governorate')->label(__('fields.governorate'))->maxLength(255),
                TextInput::make('district')->label(__('fields.district'))->maxLength(255),
                Textarea::make('address')->label(__('fields.address'))->columnSpanFull(),
                TextInput::make('latitude')
                    ->label(__('fields.latitude'))
                    ->numeric()
                    ->minValue(-90)
                    ->maxValue(90)
                    ->step('any')
                    ->requiredWith('longitude')
                    ->disabled(fn (Get $get, ?Farm $record): bool => ! self::canConfigureMap($record) || (bool) $get('map_locked'))
                    ->dehydrated(fn (?Farm $record): bool => self::canConfigureMap($record)),
                TextInput::make('longitude')
                    ->label(__('fields.longitude'))
                    ->numeric()
                    ->minValue(-180)
                    ->maxValue(180)
                    ->step('any')
                    ->requiredWith('latitude')
                    ->disabled(fn (Get $get, ?Farm $record): bool => ! self::canConfigureMap($record) || (bool) $get('map_locked'))
                    ->dehydrated(fn (?Farm $record): bool => self::canConfigureMap($record)),
                Hidden::make('map_zoom')->default((int) config('map.default_farm_zoom', 17)),
                Toggle::make('map_locked')
                    ->label(__('fields.map_locked'))
                    ->helperText(__('fields.map_locked_help'))
                    ->columnSpanFull()
                    ->live()
                    ->disabled(fn (?Farm $record): bool => ! self::canConfigureMap($record))
                    ->rule(fn (Get $get, ?Farm $record) => function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
                        if (! $value) {
                            return;
                        }
                        $hasCoords = filled($get('latitude')) && filled($get('longitude'));
                        $hasExisting = $record instanceof Farm && ($record->location !== null || app(MapPresenter::class)->bounds($record) !== null);
                        if (! $hasCoords && ! $hasExisting) {
                            $fail(__('messages.map_lock_needs_location'));
                        }
                    }),
                View::make('filament.partials.farm-location-map')
                    ->columnSpanFull()
                    ->viewData(fn (?Farm $record): array => ['config' => self::mapPickerConfig($record)]),
                TextInput::make('area_m2')->label(__('fields.area_m2'))->numeric()->minValue(0)
                    ->helperText(__('fields.area_m2_help')),
                TextInput::make('elevation_m')->label(__('fields.elevation_m'))->numeric(),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))->searchable()->sortable(),
                TextColumn::make('code')->label(__('fields.code'))->searchable()->toggleable(),
                TextColumn::make('governorate')->label(__('fields.governorate'))->toggleable(),
                TextColumn::make('area_m2')->label(__('fields.area_m2'))->numeric(2)->sortable(),
                IconColumn::make('is_active')->label(__('fields.is_active'))->boolean(),
                TextColumn::make('created_at')->label(__('fields.created_at'))->dateTime()->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label(__('fields.is_active')),
                TrashedFilter::make(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->defaultSort('name');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListFarms::route('/'),
            'create' => Pages\CreateFarm::route('/create'),
            'edit' => Pages\EditFarm::route('/{record}/edit'),
        ];
    }
}

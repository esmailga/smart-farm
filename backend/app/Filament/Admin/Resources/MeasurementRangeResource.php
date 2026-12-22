<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Enums\LabMethod;
use App\Domains\Analysis\Enums\Measurement;
use App\Domains\Analysis\Models\MeasurementRange;
use App\Filament\Admin\Resources\MeasurementRangeResource\Pages;
use App\Filament\Concerns\CalendarSchema;
use App\Filament\Concerns\TranslatedResource;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/**
 * What counts as low and high in soil, water and leaf tests, decided by the platform for
 * every organization. Nothing is filled in beforehand: published guides disagree.
 */
class MeasurementRangeResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = MeasurementRange::class;

    protected static string $translationKey = 'measurement_range';

    protected static ?string $navigationGroupKey = 'catalogue';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBeaker;

    protected static ?int $navigationSort = 6;

    public static function form(Schema $schema): Schema
    {
        $unit = fn (Get $get) => self::measurement($get('measurement'))?->unit(self::kind($get('kind')) ?? AnalysisKind::Soil);

        return $schema->columns(2)->components([
            Select::make('kind')->label(__('fields.test_kind'))->options(AnalysisKind::class)->required()->live()
                ->afterStateUpdated(function ($set): void {
                    $set('measurement', null);
                    $set('method', null);
                }),
            Select::make('measurement')->label(__('fields.measurement'))->required()->live()->searchable()
                ->options(fn (Get $get) => self::measurements(self::kind($get('kind'))))
                ->afterStateUpdated(fn ($set) => $set('method', null))
                ->rule(fn (Get $get, ?MeasurementRange $record) => function (string $attribute, mixed $value, \Closure $fail) use ($get, $record): void {
                    $exists = MeasurementRange::query()->where('kind', self::kind($get('kind')))->where('measurement', self::measurement($value))
                        ->where('crop_id', $get('crop_id') ?: null)->where('method', self::method($get('method')))
                        ->when($record, fn ($q) => $q->whereKeyNot($record->getKey()))->exists();
                    if ($exists) {
                        $fail(__('messages.measurement_range_exists'));
                    }
                }),
            Select::make('crop_id')->label(__('fields.crop'))->placeholder(__('fields.test_all_crops'))->searchable()
                ->options(fn () => CalendarSchema::crops())->hidden(fn (Get $get) => self::kind($get('kind')) === AnalysisKind::Water),
            Select::make('method')->label(__('fields.lab_method'))->placeholder(__('fields.test_any_method'))
                ->options(fn (Get $get) => self::methods($get))->visible(fn (Get $get) => self::methods($get) !== []),
            Grid::make(2)->columnSpanFull()->schema([
                TextInput::make('low_below')->label(__('fields.low_below'))->numeric()->minValue(0)->suffix($unit)
                    ->helperText(__('fields.range_limits_help'))
                    ->requiredWithout('high_above')->validationMessages(['required_without' => __('messages.measurement_range_one_limit')]),
                TextInput::make('high_above')->label(__('fields.high_above'))->numeric()->minValue(0)->suffix($unit)
                    ->rule(fn (Get $get) => function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                        if (is_numeric($value) && is_numeric($get('low_below')) && (float) $value < (float) $get('low_below')) {
                            $fail(__('messages.measurement_range_order'));
                        }
                    }),
            ]),
            Section::make(__('sections.fertilizer_change'))->description(__('fields.fertilizer_change_help'))->columns(2)->columnSpanFull()
                ->visible(fn (Get $get) => in_array(self::kind($get('kind')), [AnalysisKind::Soil, AnalysisKind::Leaf], true) && self::measurement($get('measurement'))?->isNutrient())
                ->schema([
                    TextInput::make('raise_percent')->label(__('fields.raise_percent'))->numeric()->minValue(0)->maxValue(200)->suffix('%'),
                    TextInput::make('reduce_percent')->label(__('fields.reduce_percent'))->numeric()->minValue(0)->maxValue(99)->suffix('%'),
                ]),
            Textarea::make('notes')->label(__('fields.notes'))->rows(2)->maxLength(2000)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        $crops = CalendarSchema::crops();
        $limit = fn (?string $state, MeasurementRange $record) => $state === null ? null
            : trim((float) $state.' '.$record->measurement->unit($record->kind));

        return $table
            ->columns([
                TextColumn::make('kind')->label(__('fields.test_kind'))->badge(),
                TextColumn::make('measurement')->label(__('fields.measurement'))
                    ->description(fn (MeasurementRange $record) => $record->method?->getLabel()),
                TextColumn::make('crop_id')->label(__('fields.crop'))
                    ->state(fn (MeasurementRange $record) => $record->crop_id ? ($crops[$record->crop_id] ?? '—') : __('fields.test_all_crops')),
                TextColumn::make('low_below')->label(__('fields.low_below'))->placeholder('—')->formatStateUsing($limit),
                TextColumn::make('high_above')->label(__('fields.high_above'))->placeholder('—')->formatStateUsing($limit),
                TextColumn::make('fertilizer_change')->label(__('sections.fertilizer_change'))->placeholder('—')
                    ->state(fn (MeasurementRange $record) => array_values(array_filter([
                        (float) $record->raise_percent > 0 ? __('enums.test_level.low').": \u{2066}+".(float) $record->raise_percent."%\u{2069}" : null,
                        (float) $record->reduce_percent > 0 ? __('enums.test_level.high').": \u{2066}−".(float) $record->reduce_percent."%\u{2069}" : null,
                    ])))->listWithLineBreaks(),
                TextColumn::make('updated_at')->label(__('fields.updated_at'))->dateTime()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('kind')->label(__('fields.test_kind'))->options(AnalysisKind::class),
                SelectFilter::make('crop_id')->label(__('fields.crop'))->options(fn () => CalendarSchema::crops()),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()])
            ->defaultSort(fn ($query) => $query->orderBy('kind')->orderBy('measurement')->orderBy('created_at'));
    }

    private static function kind(mixed $value): ?AnalysisKind
    {
        return $value instanceof AnalysisKind ? $value : AnalysisKind::tryFrom((string) $value);
    }

    private static function measurement(mixed $value): ?Measurement
    {
        return $value instanceof Measurement ? $value : Measurement::tryFrom((string) $value);
    }

    private static function method(mixed $value): ?LabMethod
    {
        return $value instanceof LabMethod ? $value : LabMethod::tryFrom((string) $value);
    }

    /** @return array<string, string> */
    private static function measurements(?AnalysisKind $kind): array
    {
        return $kind ? collect(Measurement::for($kind))->mapWithKeys(fn (Measurement $m) => [$m->value => $m->getLabel()])->all() : [];
    }

    /** @return array<string, string> */
    private static function methods(Get $get): array
    {
        $kind = self::kind($get('kind'));
        $measurement = self::measurement($get('measurement'));

        return $kind && $measurement ? collect($measurement->methods($kind))->mapWithKeys(fn (LabMethod $m) => [$m->value => $m->getLabel()])->all() : [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListMeasurementRanges::route('/'),
            'create' => Pages\CreateMeasurementRange::route('/create'),
            'edit' => Pages\EditMeasurementRange::route('/{record}/edit'),
        ];
    }
}

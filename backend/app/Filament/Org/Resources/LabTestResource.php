<?php

namespace App\Filament\Org\Resources;

use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Enums\FieldCheck;
use App\Domains\Analysis\Enums\LabMethod;
use App\Domains\Analysis\Enums\Measurement;
use App\Domains\Analysis\Enums\SoilTexture;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Services\LabTests;
use App\Domains\Farms\Models\Farm;
use App\Filament\Concerns\CalendarSchema;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\LabTestResource\Pages;
use App\Filament\Org\Resources\LabTestResource\SuggestedAmounts;
use App\Models\User;
use App\Support\Filament\PanelFarms;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\FusedGroup;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;

/**
 * Soil, irrigation water and leaf tests of the farms a person can open: the sample, its
 * numbers (labelled low, suitable or high once the platform has set the range), what was
 * seen in the field and the reviewer's advice. Doctors and engineers share them.
 */
class LabTestResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = LabTest::class;

    protected static string $translationKey = 'lab_test';

    protected static ?string $navigationGroupKey = 'operations';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBeaker;

    protected static ?int $navigationSort = 3;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereIn('farm_id', array_keys(static::farms('viewFarm')))->with(['farm', 'landUnit', 'source', 'results']);
    }

    public static function form(Schema $schema): Schema
    {
        $soil = fn (Get $get) => static::kind($get('kind')) === AnalysisKind::Soil;
        $water = fn (Get $get) => static::kind($get('kind')) === AnalysisKind::Water;

        return $schema->columns(1)->components([
            Section::make(__('sections.sample'))->columns(3)->schema([
                Select::make('kind')->label(__('fields.test_kind'))->options(AnalysisKind::class)->default(AnalysisKind::Soil->value)
                    ->required()->live()->selectablePlaceholder(false)->disabledOn('edit'),
                Select::make('farm_id')->label(__('fields.farm'))->options(fn () => static::farms('collectOnFarm'))->required()->live()
                    ->default(fn () => count(static::farms('collectOnFarm')) === 1 ? array_key_first(static::farms('collectOnFarm')) : null)
                    ->in(fn () => array_keys(static::farms('collectOnFarm')))->disabledOn('edit')
                    ->afterStateUpdated(function ($set): void {
                        $set('land_unit_id', null);
                        $set('irrigation_asset_id', null);
                    }),
                DatePicker::make('sampled_on')->label(__('fields.sampled_on'))->default(fn () => tenant()->today())
                    // A test that was only asked for has no sample yet, unless its results are typed in.
                    ->required(fn (?LabTest $record, Get $get) => $record === null || $record->sampled_on !== null
                        || collect((array) $get('results'))->flatten(1)->contains(fn ($row) => filled($row['value'] ?? null)))
                    ->maxDate(fn (Get $get) => (Farm::query()->find($get('farm_id')) ?? tenant())->today()),
                Select::make('land_unit_id')->label(__('fields.section'))->placeholder(__('fields.whole_farm'))->searchable()
                    ->options(fn (Get $get) => FertilizationPlanResource::sections($get('farm_id')))->hidden($water),
                Select::make('irrigation_asset_id')->label(__('fields.water_source'))->placeholder(__('fields.water_source_unknown'))
                    ->options(fn (Get $get) => IrrigationPlanResource::sources($get('farm_id')))->visible($water),
                Select::make('crop_id')->label(__('fields.crop'))->placeholder('—')->searchable()
                    ->options(fn () => CalendarSchema::crops())->hidden($water)
                    ->required(fn (Get $get) => static::kind($get('kind')) === AnalysisKind::Leaf),
                TextInput::make('lab_name')->label(__('fields.lab_name'))->maxLength(255),
                TextInput::make('depth_from_cm')->label(__('fields.depth_from'))->integer()->minValue(0)->maxValue(500)->visible($soil),
                TextInput::make('depth_to_cm')->label(__('fields.depth_to'))->integer()->minValue(1)->maxValue(500)->visible($soil)
                    ->rule(fn (Get $get) => function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                        if (is_numeric($get('depth_from_cm')) && is_numeric($value) && (int) $value <= (int) $get('depth_from_cm')) {
                            $fail(__('messages.lab_test_depth_order'));
                        }
                    }),
                TextInput::make('spots')->label(__('fields.spots'))->integer()->minValue(1)->maxValue(500)->hidden($water)
                    ->helperText(__('fields.spots_help')),
                Textarea::make('notes')->label(__('fields.notes'))->rows(2)->maxLength(5000)->columnSpanFull(),
            ]),
            ...array_map(fn (AnalysisKind $kind) => Section::make(__('sections.test_results'))->columns(3)->key("results_{$kind->value}")
                ->description($kind === AnalysisKind::Soil ? __('fields.lab_method_help') : null)
                ->visible(fn (Get $get) => static::kind($get('kind')) === $kind && static::canEnter($get('farm_id')))
                ->schema([
                    ...($kind === AnalysisKind::Soil ? [
                        Select::make('texture')->label(__('fields.soil_texture'))->options(SoilTexture::class)->placeholder('—'),
                    ] : []),
                    ...array_map(fn (Measurement $m) => static::resultInput($kind, $m), Measurement::for($kind)),
                ]), AnalysisKind::cases()),
            Section::make(__('sections.field_check'))->columns(3)->visible($soil)->collapsible()->schema(
                array_map(fn (FieldCheck $check) => Select::make("field_check.{$check->value}")->label($check->getLabel())
                    ->options($check->answerOptions())->placeholder('—'), FieldCheck::cases()),
            ),
        ]);
    }

    /** One number with its unit and, where it matters, the lab's method. */
    private static function resultInput(AnalysisKind $kind, Measurement $measurement): FusedGroup
    {
        $path = "results.{$kind->value}.{$measurement->value}";
        $methods = $measurement->methods($kind);
        $value = TextInput::make("{$path}.value")->label($measurement->getLabel())->hiddenLabel()->placeholder('—')
            ->numeric()->minValue(0)->maxValue($measurement->max($kind))->suffix($measurement->unit($kind));

        return FusedGroup::make([
            $value,
            ...($methods === [] ? [] : [
                Select::make("{$path}.method")->label(__('fields.lab_method'))->hiddenLabel()->placeholder(__('fields.lab_method_unknown'))
                    ->options(collect($methods)->mapWithKeys(fn (LabMethod $m) => [$m->value => $m->getLabel()])->all()),
            ]),
        ])->label($measurement->getLabel());
    }

    public static function infolist(Schema $schema): Schema
    {
        $crops = CalendarSchema::crops();

        return $schema->columns(1)->components([
            Section::make(__('sections.sample'))->columns(4)->schema([
                TextEntry::make('kind')->label(__('fields.test_kind'))->badge(),
                TextEntry::make('state')->label(__('fields.status'))->badge()
                    ->state(fn (LabTest $record) => __('enums.lab_test_state.'.$record->state()))
                    ->color(fn (LabTest $record) => static::stateColor($record)),
                TextEntry::make('farm.name')->label(__('fields.farm')),
                TextEntry::make('place')->label(__('fields.place'))->state(fn (LabTest $record) => $record->place()),
                TextEntry::make('sampled_on')->label(__('fields.sampled_on'))->date()->placeholder(__('fields.not_sampled_yet')),
                TextEntry::make('sampler.name')->label(__('fields.sampled_by'))->placeholder('—'),
                TextEntry::make('crop_id')->label(__('fields.crop'))->placeholder('—')->hidden(fn (LabTest $record) => $record->kind === AnalysisKind::Water)
                    ->formatStateUsing(fn (?string $state) => $crops[$state] ?? '—'),
                TextEntry::make('lab_name')->label(__('fields.lab_name'))->placeholder('—'),
                TextEntry::make('depth')->label(__('fields.depth'))->placeholder('—')->visible(fn (LabTest $record) => $record->kind === AnalysisKind::Soil)
                    ->state(fn (LabTest $record) => $record->depth_to_cm === null ? null : __('fields.depth_range', ['from' => $record->depth_from_cm ?? 0, 'to' => $record->depth_to_cm])),
                TextEntry::make('spots')->label(__('fields.spots'))->placeholder('—')->hidden(fn (LabTest $record) => $record->kind === AnalysisKind::Water),
                TextEntry::make('texture')->label(__('fields.soil_texture'))->placeholder('—')->visible(fn (LabTest $record) => $record->kind === AnalysisKind::Soil),
                TextEntry::make('requester.name')->label(__('fields.requested_by'))->visible(fn (LabTest $record) => $record->requested_at !== null)->placeholder('—'),
                TextEntry::make('due_on')->label(__('fields.due_on'))->date()->visible(fn (LabTest $record) => $record->sampled_on === null && $record->due_on !== null),
                TextEntry::make('health_case')->label(__('resources.health_case.singular'))->color('primary')
                    ->visible(fn (LabTest $record) => $record->healthCase !== null && Gate::allows('view', $record->healthCase))
                    ->state(fn (LabTest $record) => $record->healthCase?->reference())
                    ->url(fn (LabTest $record) => HealthCaseResource::getUrl('view', ['record' => $record->health_case_id])),
                TextEntry::make('request_note')->label(__('fields.request_note'))->columnSpanFull()->visible(fn (LabTest $record) => filled($record->request_note)),
                TextEntry::make('notes')->label(__('fields.notes'))->columnSpanFull()->visible(fn (LabTest $record) => filled($record->notes)),
            ]),
            Section::make(__('sections.test_results'))->schema([
                ViewEntry::make('readings')->hiddenLabel()->view('filament.partials.lab-test-readings')
                    ->state(fn (LabTest $record) => app(LabTests::class)->readings($record)),
            ]),
            Section::make(__('sections.review'))->columns(3)->schema([
                TextEntry::make('review_outdated')->hiddenLabel()->color('danger')->columnSpanFull()
                    ->state(__('messages.lab_test_changed_since_review'))
                    ->visible(fn (LabTest $record) => $record->state() === 'changed_since_review'),
                TextEntry::make('advice')->label(__('fields.advice'))->placeholder(__('fields.no_advice'))->columnSpan(2)
                    ->formatStateUsing(fn (string $state) => new HtmlString(nl2br(e($state)))),
                TextEntry::make('reviewer.name')->label(__('fields.reviewed_by'))->placeholder('—')
                    ->formatStateUsing(fn (string $state, LabTest $record) => __('fields.reviewed_by_on', [
                        'name' => $state, 'date' => $record->reviewed_at?->setTimezone($record->farm->timezone)->translatedFormat('j F Y'),
                    ])),
            ]),
            SuggestedAmounts::section(),
            Section::make(__('sections.field_check'))->columns(3)->visible(fn (LabTest $record) => filled($record->field_check))->schema(
                array_map(fn (FieldCheck $check) => TextEntry::make("check_{$check->value}")->label($check->getLabel())
                    ->visible(fn (LabTest $record) => isset($record->field_check[$check->value]))
                    ->state(fn (LabTest $record) => isset($record->field_check[$check->value]) ? $check->answerLabel($record->field_check[$check->value]) : null), FieldCheck::cases()),
            ),
        ]);
    }

    public static function table(Table $table): Table
    {
        $crops = CalendarSchema::crops();

        return $table
            ->columns([
                TextColumn::make('sampled_on')->label(__('fields.sampled_on'))->date()->sortable()->placeholder(fn (LabTest $record) => $record->due_on ? __('fields.due_on').' '.$record->due_on->translatedFormat('j F Y') : __('fields.not_sampled_yet')),
                TextColumn::make('kind')->label(__('fields.test_kind'))->badge(),
                TextColumn::make('place')->label(__('fields.place'))->state(fn (LabTest $record) => $record->place())
                    ->description(fn (LabTest $record) => $record->farm?->name),
                TextColumn::make('crop_id')->label(__('fields.crop'))->placeholder('—')->formatStateUsing(fn (?string $state) => $crops[$state] ?? '—'),
                TextColumn::make('lab_name')->label(__('fields.lab_name'))->placeholder('—')->toggleable(),
                TextColumn::make('state')->label(__('fields.status'))->badge()
                    ->state(fn (LabTest $record) => __('enums.lab_test_state.'.$record->state()))
                    ->color(fn (LabTest $record) => static::stateColor($record)),
            ])
            ->filters([
                SelectFilter::make('kind')->label(__('fields.test_kind'))->options(AnalysisKind::class),
                SelectFilter::make('state')->label(__('fields.status'))
                    ->options(collect(['requested', 'awaiting_results', 'to_review', 'reviewed'])->mapWithKeys(fn (string $s) => [$s => __("enums.lab_test_state.{$s}")])->all())
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'requested' => $query->whereNull('sampled_on'),
                        'awaiting_results' => $query->whereNotNull('sampled_on')->whereDoesntHave('results'),
                        'to_review' => $query->whereNotNull('sampled_on')->whereHas('results')->where(fn (Builder $q) => $q->whereNull('reviewed_at')->orWhereNotNull('changed_after_review_at')),
                        'reviewed' => $query->whereHas('results')->whereNotNull('reviewed_at')->whereNull('changed_after_review_at'),
                        default => $query,
                    }),
                SelectFilter::make('farm_id')->label(__('fields.farm'))->options(fn () => static::farms('viewFarm')),
                SelectFilter::make('land_unit_id')->label(__('fields.section'))->searchable()
                    ->options(fn () => collect(static::farms('viewFarm'))->mapWithKeys(fn (string $name, string $id) => [$name => FertilizationPlanResource::sections($id)])->filter()->all()),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()])
            ->defaultSort('sampled_on', 'desc');
    }

    public static function kind(mixed $value): ?AnalysisKind
    {
        return $value instanceof AnalysisKind ? $value : AnalysisKind::tryFrom((string) $value);
    }

    /** Whether the person may enter results on the chosen farm. */
    public static function canEnter(?string $farmId): bool
    {
        return $farmId !== null && array_key_exists($farmId, static::farms('enterOnFarm'));
    }

    private static function stateColor(LabTest $test): string
    {
        return match ($test->state()) {
            'reviewed' => 'success',
            'to_review' => 'info',
            'changed_since_review', 'requested' => 'warning',
            default => 'gray',
        };
    }

    /** @return array<string, string> the panel's farms where the person holds this ability (viewFarm, collectOnFarm, enterOnFarm) */
    public static function farms(string $ability): array
    {
        $user = auth()->user();

        return $user instanceof User ? Farm::query()->orderBy('name')->get()
            ->filter(fn (Farm $farm) => Gate::forUser($user)->allows($ability, [LabTest::class, $farm]) && PanelFarms::includes($farm))
            ->mapWithKeys(fn (Farm $farm) => [$farm->id => $farm->name])->all() : [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListLabTests::route('/'),
            'create' => Pages\CreateLabTest::route('/create'),
            'view' => Pages\ViewLabTest::route('/{record}'),
            'edit' => Pages\EditLabTest::route('/{record}/edit'),
        ];
    }
}

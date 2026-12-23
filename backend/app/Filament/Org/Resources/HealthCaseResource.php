<?php

namespace App\Filament\Org\Resources;

use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\PlantStem;
use App\Domains\Health\Enums\CaseSeverity;
use App\Domains\Health\Enums\CaseStatus;
use App\Domains\Health\Models\Diagnosis;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\HealthCondition;
use App\Domains\Health\Services\FieldHistory;
use App\Domains\Health\Services\KnowledgeBase;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\HealthCaseResource\Pages;
use App\Filament\Org\Resources\HealthCaseResource\RelationManagers;
use App\Models\User;
use App\Support\Filament\PanelFarms;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Health cases of the farms a person can see. Doctors examine, diagnose and send lab
 * samples here (when the farm has the Agricultural doctor module); managers assign a
 * doctor, set the priority and close cases.
 */
class HealthCaseResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = HealthCase::class;

    protected static string $translationKey = 'health_case';

    protected static ?string $navigationGroupKey = 'health';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHeart;

    protected static ?int $navigationSort = 0;

    protected static ?string $recordTitleAttribute = 'number';

    public static function canViewAny(): bool
    {
        return static::visibleFarms() !== [];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereIn('health_cases.farm_id', array_keys(static::visibleFarms()));
    }

    public static function getNavigationBadge(): ?string
    {
        $open = static::getEloquentQuery()->where('status', CaseStatus::Open->value)->count();

        return $open > 0 ? (string) $open : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getRecordTitle(?Model $record): string
    {
        return $record instanceof HealthCase ? __('resources.health_case.singular').' '.$record->reference() : '';
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            Section::make(__('sections.case_summary'))->columnSpan(2)->columns(3)->schema([
                TextEntry::make('status')->label(__('fields.status'))->badge(),
                TextEntry::make('severity')->label(__('fields.severity'))->badge(),
                TextEntry::make('priority')->label(__('fields.priority'))->badge(),
                TextEntry::make('farm.name')->label(__('fields.farm')),
                TextEntry::make('place')->label(__('fields.place'))
                    ->state(fn (HealthCase $record) => static::place($record)),
                TextEntry::make('crop')->label(__('fields.crop'))->placeholder('—')
                    ->state(fn (HealthCase $record) => $record->crop_id ? app(CropCatalogue::class)->byId($record->organization_id)->get($record->crop_id)['name'] ?? null : null),
                TextEntry::make('opener.name')->label(__('fields.reported_by'))->placeholder('—'),
                TextEntry::make('opened_at')->label(__('fields.reported_at'))->dateTime(),
                TextEntry::make('source')->label(__('fields.case_source')),
                TextEntry::make('doctor.name')->label(__('fields.doctor'))->placeholder(__('fields.no_doctor')),
                TextEntry::make('outcome')->label(__('fields.outcome'))->placeholder('—')
                    ->visible(fn (HealthCase $record) => $record->status === CaseStatus::Closed),
                TextEntry::make('closing_note')->label(__('fields.closing_note'))->placeholder('—')->columnSpanFull()
                    ->visible(fn (HealthCase $record) => $record->status === CaseStatus::Closed),
                TextEntry::make('description')->label(__('fields.description'))->placeholder('—')->columnSpanFull(),
                TextEntry::make('reported_symptoms')->label(__('fields.reported_symptoms'))->badge()->color('warning')->columnSpanFull()
                    ->placeholder('—')
                    ->state(fn (HealthCase $record) => static::symptomNames($record, reported: true)),
                ImageEntry::make('reported_photos')->label(__('fields.photos'))->alt(__('fields.photos'))->columnSpanFull()->imageHeight(96)
                    ->visible(fn (HealthCase $record) => $record->photos()->whereNull('health_case_examination_id')->exists())
                    ->state(fn (HealthCase $record) => $record->photos()->whereNull('health_case_examination_id')->get()
                        ->map(fn ($p) => route('farms.case-photos.show', [$record->farm_id, $p->id]))->all()),
            ]),
            Section::make(__('sections.likely_causes'))->columnSpan(1)->schema([
                TextEntry::make('checker')->label(__('sections.likely_causes'))->hiddenLabel()->listWithLineBreaks()->placeholder(__('fields.no_suggestions'))
                    ->state(fn (HealthCase $record) => collect(static::suggestions($record))
                        ->map(fn (array $r) => __('fields.suggestion', ['name' => $r['condition']->name, 'score' => $r['score']]))->all()),
                TextEntry::make('plants')->label(__('fields.plants'))->badge()->color('gray')->limitList(20)->placeholder('—')
                    ->state(fn (HealthCase $record) => $record->plants()->orderBy('tag_code')->limit(21)->pluck('tag_code')->all())
                    ->extraAttributes(['dir' => 'ltr']),
                // Crops that grow in mats: the stems the problem was seen on.
                TextEntry::make('stems')->label(__('fields.affected_stems'))->badge()->color('warning')
                    ->state(fn (HealthCase $record) => $record->stems()->with('plant:id,tag_code')->get()
                        ->map(fn (PlantStem $s) => $s->plant->tag_code.' · '.$s->label())->all())
                    ->visible(fn (HealthCase $record) => $record->stems()->exists()),
                TextEntry::make('web_link')->label(__('fields.open_on_phone'))->hiddenLabel()
                    ->state(__('fields.open_on_phone'))
                    ->url(fn (HealthCase $record) => route('farms.cases.show', [$record->farm_id, $record->id]))->color('primary'),
            ]),
            Section::make(__('history.title'))->description(__('history.description', ['months' => FieldHistory::MONTHS]))
                ->columnSpanFull()->collapsible()->schema([
                    Tabs::make('field_history')->label(__('history.title'))->contained(false)->tabs(array_map(
                        fn (string $category) => Tab::make(__("history.categories.{$category}"))
                            ->visible(fn (?HealthCase $record) => $record !== null
                                && in_array($category, app(FieldHistory::class)->categoriesFor($record, static::history($record)), true))
                            ->badge(fn (?HealthCase $record) => $record ? (static::history($record)[$category]['count'] ?: null) : null)
                            ->schema([
                                ViewEntry::make("history_{$category}")->label(__("history.categories.{$category}"))->hiddenLabel()
                                    ->view('filament.partials.field-history', ['category' => $category])
                                    ->state(fn (HealthCase $record) => static::history($record)[$category]),
                            ]),
                        FieldHistory::CATEGORIES,
                    )),
                ]),
        ]);
    }

    /** @var array<string, array<string, array{count: int, entries: list<array<string, mixed>>}>> */
    private static array $history = [];

    /** The case's field history, worked out once per request. */
    public static function history(HealthCase $case): array
    {
        return static::$history[$case->id] ??= app(FieldHistory::class)->forCase($case);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['farm', 'landUnit', 'doctor', 'diagnoses'])->withCount('plants'))
            ->columns([
                TextColumn::make('number')->label(__('fields.case_number'))->formatStateUsing(fn (int $state) => '#'.$state)->sortable()
                    ->searchable(query: fn (Builder $query, string $search) => $query->where('number', (int) ltrim($search, '#'))),
                TextColumn::make('status')->label(__('fields.status'))->badge(),
                TextColumn::make('severity')->label(__('fields.severity'))->badge(),
                TextColumn::make('priority')->label(__('fields.priority'))->badge()->toggleable(),
                TextColumn::make('farm.name')->label(__('fields.farm'))->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('place')->label(__('fields.place'))->state(fn (HealthCase $record) => static::place($record)),
                TextColumn::make('diagnosis')->label(__('fields.diagnosis'))->placeholder(__('fields.not_diagnosed'))->listWithLineBreaks()
                    ->state(fn (HealthCase $record) => $record->diagnoses->filter(fn (Diagnosis $d) => $d->status->value !== 'ruled_out')
                        ->map(fn (Diagnosis $d) => static::conditionName($record, $d->health_condition_id).' ('.$d->status->getLabel().')')->values()->all()),
                TextColumn::make('doctor.name')->label(__('fields.doctor'))->placeholder('—')->toggleable(),
                TextColumn::make('opened_at')->label(__('fields.reported_at'))->date()->sortable(),
            ])
            ->filters([
                Filter::make('active')->label(__('fields.active_cases'))->default()
                    ->query(fn (Builder $query) => $query->active()),
                SelectFilter::make('status')->label(__('fields.status'))->options(CaseStatus::class),
                SelectFilter::make('severity')->label(__('fields.severity'))->options(CaseSeverity::class),
                SelectFilter::make('farm_id')->label(__('fields.farm'))->options(fn () => static::visibleFarms()),
                Filter::make('mine')->label(__('fields.my_cases'))
                    ->query(fn (Builder $query) => $query->where('assigned_to', auth()->id())),
            ])
            ->recordActions([ViewAction::make()])
            ->defaultSort(fn (Builder $query) => $query->orderByRaw("CASE WHEN priority = 'urgent' THEN 0 ELSE 1 END")->orderByDesc('opened_at'));
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\ExaminationsRelationManager::class,
            RelationManagers\DiagnosesRelationManager::class,
            RelationManagers\LabSamplesRelationManager::class,
            RelationManagers\PrescriptionsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListHealthCases::route('/'),
            'view' => Pages\ViewHealthCase::route('/{record}'),
        ];
    }

    /** @return array<string, string> farms whose cases the person sees: id => name */
    public static function visibleFarms(): array
    {
        $user = auth()->user();
        if (! $user instanceof User || ! tenancy()->initialized) {
            return [];
        }

        return Farm::query()->orderBy('name')->get()
            ->filter(fn (Farm $farm) => Gate::forUser($user)->allows('viewAll', [HealthCase::class, $farm]) && PanelFarms::includes($farm))
            ->mapWithKeys(fn (Farm $farm) => [$farm->id => $farm->name])->all();
    }

    public static function place(HealthCase $case): string
    {
        $count = $case->plants_count ?? $case->plants()->count();
        $parts = array_filter([
            $case->landUnit?->name,
            $count > 0 ? __('fields.plants_count', ['count' => $count]) : null,
        ]);

        return $parts === [] ? '—' : implode(' · ', $parts);
    }

    public static function conditionName(HealthCase $case, string $conditionId): string
    {
        $knowledge = app(KnowledgeBase::class);

        return $knowledge->conditions($case->organization_id)->get($conditionId)?->name
            ?? $knowledge->conditionName($conditionId, $case->organization_id);
    }

    /** @return list<string> */
    public static function symptomNames(HealthCase $case, bool $reported = false, ?string $examinationId = null): array
    {
        $symptoms = app(KnowledgeBase::class)->symptoms($case->organization_id, withInactive: true);

        return $case->symptoms()
            ->when($reported, fn ($q) => $q->whereNull('health_case_examination_id'))
            ->when($examinationId, fn ($q) => $q->where('health_case_examination_id', $examinationId))
            ->pluck('symptom_id')->unique()
            ->map(fn (string $id) => $symptoms->get($id)?->name)->filter()->values()->all();
    }

    /**
     * Symptom checker results for everything seen on the case so far.
     *
     * @return list<array{condition: HealthCondition, score: int, matched: list<string>, missing: list<string>}>
     */
    public static function suggestions(HealthCase $case, int $limit = 5): array
    {
        $seen = $case->symptoms()->pluck('symptom_id')->unique()->values()->all();

        return array_slice(app(KnowledgeBase::class)->check($case->organization_id, $case->crop_id, $seen), 0, $limit);
    }
}

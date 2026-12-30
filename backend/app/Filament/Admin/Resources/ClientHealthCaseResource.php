<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Health\Enums\CaseSeverity;
use App\Domains\Health\Enums\CaseStatus;
use App\Domains\Health\Models\Diagnosis;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\HealthCaseExamination;
use App\Domains\Health\Models\HealthCondition;
use App\Domains\Health\Models\Prescription;
use App\Domains\Health\Models\PrescriptionLine;
use App\Filament\Admin\Concerns\ReadOnlyClientResource;
use App\Filament\Admin\Resources\ClientHealthCaseResource\Pages;
use App\Filament\Concerns\TranslatedResource;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Read-only view of all organizations' plant health cases, diagnoses, examinations, and prescriptions. */
class ClientHealthCaseResource extends Resource
{
    use ReadOnlyClientResource;
    use TranslatedResource;

    protected static ?string $model = HealthCase::class;

    protected static ?string $slug = 'client-health-cases';

    protected static string $translationKey = 'client_health_case';

    protected static ?string $navigationGroupKey = 'client_data';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHeart;

    protected static ?int $navigationSort = 4;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes()
            ->whereNull('health_cases.deleted_at')
            ->with(['organization', 'farm', 'landUnit', 'opener', 'doctor'])
            ->withCount(['diagnoses', 'prescriptions']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('number')->label(__('fields.case_number'))->formatStateUsing(fn (HealthCase $record) => $record->reference())->sortable(),
                TextColumn::make('organization.name')->label(__('resources.organization.singular'))->searchable()
                    ->description(fn (HealthCase $record) => $record->farm?->name),
                TextColumn::make('status')->label(__('fields.status'))->badge(),
                TextColumn::make('severity')->label(__('fields.severity'))->badge(),
                TextColumn::make('diagnoses_count')->label(__('fields.diagnoses_count')),
                TextColumn::make('prescriptions_count')->label(__('resources.prescription.plural')),
                TextColumn::make('opened_at')->label(__('fields.reported_at'))->dateTime()->sortable(),
            ])
            ->filters([
                self::organizationFilter(),
                self::farmFilter(),
                SelectFilter::make('status')->label(__('fields.status'))->options(CaseStatus::class),
                SelectFilter::make('severity')->label(__('fields.severity'))->options(CaseSeverity::class),
            ])
            ->recordActions([ViewAction::make()])
            ->defaultSort('opened_at', 'desc');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make(__('sections.case_summary'))->columns(3)->schema([
                TextEntry::make('reference')->label(__('fields.case_number'))->state(fn (HealthCase $record) => $record->reference()),
                TextEntry::make('organization.name')->label(__('resources.organization.singular')),
                TextEntry::make('farm.name')->label(__('fields.farm')),
                TextEntry::make('status')->label(__('fields.status'))->badge(),
                TextEntry::make('severity')->label(__('fields.severity'))->badge(),
                TextEntry::make('priority')->label(__('fields.priority'))->badge(),
                TextEntry::make('landUnit.name')->label(__('fields.section'))->placeholder(__('fields.whole_farm')),
                TextEntry::make('crop')->label(__('fields.crop'))->placeholder('—')
                    ->state(fn (HealthCase $record) => $record->crop_id ? app(CropCatalogue::class)->byId($record->organization_id)->get($record->crop_id)['name'] ?? null : null),
                TextEntry::make('opener.name')->label(__('fields.reported_by'))->placeholder('—'),
                TextEntry::make('doctor.name')->label(__('fields.doctor'))->placeholder(__('fields.no_doctor')),
                TextEntry::make('opened_at')->label(__('fields.reported_at'))->dateTime(),
                TextEntry::make('outcome')->label(__('fields.outcome'))->badge()->placeholder('—'),
                TextEntry::make('description')->label(__('fields.description'))->placeholder('—')->columnSpanFull(),
                TextEntry::make('closing_note')->label(__('fields.closing_note'))->placeholder('—')->columnSpanFull(),
            ]),
            Section::make(__('sections.diagnoses'))->schema([
                RepeatableEntry::make('diagnoses')->label(__('sections.diagnoses'))->hiddenLabel()->placeholder('—')
                    ->state(function (HealthCase $record): array {
                        $conditions = HealthCondition::query()
                            ->visibleCatalogue($record->organization_id)
                            ->get()
                            ->keyBy(fn (HealthCondition $c) => $c->rootId());

                        return $record->diagnoses()->with('doctor')->get()->map(fn (Diagnosis $d) => [
                            'condition' => $conditions->get($d->health_condition_id)?->name ?? '—',
                            'status' => $d->status->getLabel(),
                            'confidence' => $d->confidence->getLabel(),
                            'by' => $d->doctor?->name ?? '—',
                            'notes' => $d->notes ?: '—',
                        ])->all();
                    })
                    ->table([
                        TableColumn::make(__('resources.health_condition.singular')),
                        TableColumn::make(__('fields.status')),
                        TableColumn::make(__('fields.confidence')),
                        TableColumn::make(__('fields.user')),
                        TableColumn::make(__('fields.notes')),
                    ])
                    ->schema([
                        TextEntry::make('condition')->weight('medium'),
                        TextEntry::make('status')->badge(),
                        TextEntry::make('confidence'),
                        TextEntry::make('by'),
                        TextEntry::make('notes'),
                    ]),
            ]),
            Section::make(__('resources.prescription.plural'))->schema([
                RepeatableEntry::make('prescriptions')->label(__('resources.prescription.plural'))->hiddenLabel()->placeholder('—')
                    ->state(fn (HealthCase $record) => $record->prescriptions()->with('lines')->get()->map(fn (Prescription $p) => [
                        'version' => 'v'.$p->version,
                        'status' => $p->status->getLabel(),
                        'starts_on' => $p->starts_on?->toDateString() ?? '—',
                        'signed_by' => $p->signed_name ?? '—',
                        'lines' => $p->lines->map(fn (PrescriptionLine $l) => implode(' · ', array_filter([
                            $l->name,
                            $l->doseLabel(),
                            $l->method?->getLabel(),
                            $l->phi_days !== null ? __('fields.phi_summary', ['days' => $l->phi_days]) : null,
                        ])))->implode("\n") ?: '—',
                    ])->all())
                    ->table([
                        TableColumn::make(__('fields.version')),
                        TableColumn::make(__('fields.status')),
                        TableColumn::make(__('fields.starts_on')),
                        TableColumn::make(__('fields.signed_by')),
                        TableColumn::make(__('fields.treatment_lines')),
                    ])
                    ->schema([
                        TextEntry::make('version'),
                        TextEntry::make('status')->badge(),
                        TextEntry::make('starts_on'),
                        TextEntry::make('signed_by'),
                        TextEntry::make('lines'),
                    ]),
            ]),
            Section::make(__('sections.examinations'))->schema([
                RepeatableEntry::make('examinations')->label(__('sections.examinations'))->hiddenLabel()->placeholder('—')
                    ->state(fn (HealthCase $record) => $record->examinations()->with('examiner')->get()->map(fn (HealthCaseExamination $e) => [
                        'date' => $e->examined_on?->toDateString() ?? '—',
                        'by' => $e->examiner?->name ?? '—',
                        'severity' => $e->severity->getLabel(),
                        'notes' => $e->notes ?: '—',
                    ])->all())
                    ->table([
                        TableColumn::make(__('fields.date')),
                        TableColumn::make(__('fields.user')),
                        TableColumn::make(__('fields.severity')),
                        TableColumn::make(__('fields.notes')),
                    ])
                    ->schema([
                        TextEntry::make('date'),
                        TextEntry::make('by'),
                        TextEntry::make('severity'),
                        TextEntry::make('notes'),
                    ]),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListClientHealthCases::route('/'),
            'view' => Pages\ViewClientHealthCase::route('/{record}'),
        ];
    }
}

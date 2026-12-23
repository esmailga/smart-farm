<?php

namespace App\Filament\Org\Resources;

use App\Domains\Analysis\Services\NutrientOverlap;
use App\Domains\Health\Enums\DoseUnit;
use App\Domains\Health\Enums\PrescriptionStatus;
use App\Domains\Health\Enums\TreatmentMethod;
use App\Domains\Health\Models\Diagnosis;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\Prescription;
use App\Domains\Health\Models\PrescriptionApplication;
use App\Domains\Health\Models\PrescriptionLine;
use App\Domains\Health\Services\Prescriptions;
use App\Domains\Inventory\Enums\ItemType;
use App\Domains\Inventory\Models\InventoryItem;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\PrescriptionResource\Pages;
use App\Support\Filament\Lines;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Prescriptions are opened from their case (Prescriptions tab); this resource holds the
 * edit page of a draft and the page of a signed version.
 */
class PrescriptionResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = Prescription::class;

    protected static string $translationKey = 'prescription';

    protected static bool $shouldRegisterNavigation = false;

    public static function canViewAny(): bool
    {
        return HealthCaseResource::visibleFarms() !== [];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereIn('prescriptions.farm_id', array_keys(HealthCaseResource::visibleFarms()));
    }

    /** Prescriptions are listed on their case; breadcrumbs lead to the case list. */
    public static function getIndexUrl(array $parameters = [], bool $isAbsolute = true, ?string $panel = null, ?Model $tenant = null, bool $shouldGuessMissingParameters = false): string
    {
        return HealthCaseResource::getUrl('index', $parameters, $isAbsolute, $panel, $tenant);
    }

    public static function getRecordTitle(?Model $record): string
    {
        return $record instanceof Prescription ? __('resources.prescription.singular').' '.$record->reference() : '';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            static::overlapWarning(),
            Section::make(__('sections.prescription_plan'))->columnSpanFull()->columns(4)->schema([
                Select::make('diagnosis_id')->label(__('fields.diagnosis'))->columnSpan(2)
                    ->options(fn (Prescription $record) => static::diagnosisOptions($record)),
                DatePicker::make('starts_on')->label(__('fields.starts_on'))->required(),
                TextInput::make('follow_up_days')->label(__('fields.follow_up_days'))->integer()->minValue(1)->maxValue(90)->required()
                    ->suffix(__('fields.days_suffix'))->helperText(__('fields.follow_up_days_help')),
                TextInput::make('applications')->label(__('fields.applications'))->integer()->minValue(1)
                    ->maxValue(Prescriptions::MAX_APPLICATIONS)->required()->live(onBlur: true),
                TextInput::make('interval_days')->label(__('fields.interval_days'))->integer()->minValue(0)->maxValue(365)
                    ->suffix(__('fields.days_suffix'))
                    ->required(fn (Get $get) => (int) $get('applications') > 1)
                    ->minValue(fn (Get $get) => (int) $get('applications') > 1 ? 1 : 0),
            ]),
            Repeater::make('lines')->label(__('fields.prescription_lines'))->columnSpanFull()
                ->relationship()
                ->orderColumn('sort')
                ->addActionLabel(__('actions.add_product'))
                ->columns(4)
                ->schema([
                    Select::make('item_id')->label(__('fields.product_in_stock'))->columnSpan(2)->searchable()
                        ->options(fn () => static::productOptions())
                        ->helperText(__('fields.product_in_stock_help'))
                        ->live()
                        ->afterStateUpdated(function (?string $state, Set $set): void {
                            $item = $state ? InventoryItem::query()->find($state) : null;
                            if ($item) {
                                $set('name', $item->name);
                                $set('active_ingredient', $item->active_ingredient);
                                $set('phi_days', $item->phi_days);
                                $set('rei_hours', $item->rei_hours);
                            }
                        }),
                    TextInput::make('name')->label(__('fields.product_or_practice'))->columnSpan(2)->required()->maxLength(255),
                    TextInput::make('active_ingredient')->label(__('fields.active_ingredient'))->columnSpan(2)->maxLength(255),
                    Select::make('method')->label(__('fields.treatment_method'))->options(TreatmentMethod::class),
                    TextInput::make('dose')->label(__('fields.dose'))->numeric()->minValue(0),
                    Select::make('dose_unit')->label(__('fields.dose_unit'))->options(DoseUnit::class)->requiredWith('dose'),
                    TextInput::make('phi_days')->label(__('fields.phi_days'))->integer()->minValue(0)->maxValue(365)
                        ->suffix(__('fields.days_suffix')),
                    TextInput::make('rei_hours')->label(__('fields.rei_hours'))->integer()->minValue(0)->maxValue(720)
                        ->suffix(__('fields.hours_suffix')),
                    Textarea::make('notes')->label(__('fields.notes'))->rows(1)->maxLength(2000),
                ]),
            Textarea::make('instructions')->label(__('fields.instructions'))->rows(3)->maxLength(5000)->columnSpan(2),
            Textarea::make('safety_notes')->label(__('fields.safety_notes'))->rows(3)->maxLength(5000)
                ->helperText(__('fields.safety_notes_help')),
        ]);
    }

    /** The same nutrient already comes from a fertilization plan (from the saved draft). */
    public static function overlapWarning(): Callout
    {
        $found = fn (?Prescription $record): array => $record?->status === PrescriptionStatus::Draft ? app(NutrientOverlap::class)->forPrescription($record) : [];

        return Callout::make(__('sections.same_nutrient_twice'))->warning()->columnSpanFull()->key('nutrient_overlap')
            ->visible(fn (?Prescription $record) => $found($record) !== [])
            ->description(fn (?Prescription $record) => Lines::html($found($record)));
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            Section::make(__('sections.prescription_plan'))->columnSpan(2)->columns(3)->schema([
                TextEntry::make('status')->label(__('fields.status'))->badge(),
                TextEntry::make('case')->label(__('resources.health_case.singular'))
                    ->state(fn (Prescription $record) => $record->healthCase?->reference())
                    ->url(fn (Prescription $record) => HealthCaseResource::getUrl('view', ['record' => $record->health_case_id]))->color('primary'),
                TextEntry::make('diagnosis')->label(__('fields.diagnosis'))->placeholder('—')
                    ->state(fn (Prescription $record) => $record->diagnosis_id && $record->healthCase
                        ? HealthCaseResource::conditionName($record->healthCase, (string) $record->diagnosis?->health_condition_id) : null),
                TextEntry::make('schedule')->label(__('fields.schedule'))->columnSpan(2)
                    ->state(fn (Prescription $record) => static::scheduleText($record)),
                TextEntry::make('follow_up_days')->label(__('fields.follow_up_days'))->suffix(' '.__('fields.days_suffix')),
                TextEntry::make('signed')->label(__('fields.signed'))->columnSpanFull()->placeholder(__('fields.not_signed'))
                    ->state(fn (Prescription $record) => $record->signed_at
                        ? __('fields.signed_by_at', ['name' => $record->signed_name, 'time' => $record->signed_at->timezone(static::timezone($record))->translatedFormat('j M Y H:i')])
                        : null),
                TextEntry::make('instructions')->label(__('fields.instructions'))->placeholder('—')->columnSpanFull(),
                TextEntry::make('safety_notes')->label(__('fields.safety_notes'))->placeholder('—')->columnSpanFull(),
            ]),
            Section::make(__('sections.applications'))->columnSpan(1)->schema([
                RepeatableEntry::make('applicationRuns')->label(__('sections.applications'))->hiddenLabel()->contained(false)->placeholder(__('fields.applications_after_signing'))
                    ->schema([
                        TextEntry::make('sequence')->label(__('fields.applications'))->hiddenLabel()->weight('bold')
                            ->formatStateUsing(fn (int $state, PrescriptionApplication $record) => __('fields.application_n', ['n' => $state, 'date' => $record->due_on->translatedFormat('j M Y')])),
                        TextEntry::make('status')->label(__('fields.status'))->hiddenLabel()->badge(),
                        TextEntry::make('applied_at')->label(__('fields.status'))->hiddenLabel()->placeholder(null)
                            ->visible(fn (PrescriptionApplication $record) => $record->applied_at !== null)
                            ->formatStateUsing(fn ($state, PrescriptionApplication $record) => __('fields.applied_by_at', [
                                'name' => $record->recorder?->name ?? '—', 'time' => $record->applied_at->translatedFormat('j M Y H:i'),
                            ])),
                    ]),
            ]),
            Section::make(__('fields.prescription_lines'))->columnSpanFull()->schema([
                RepeatableEntry::make('lines')->label(__('fields.prescription_lines'))->hiddenLabel()->columns(5)->schema([
                    TextEntry::make('name')->label(__('fields.product_or_practice'))->weight('bold')
                        ->belowContent(fn (PrescriptionLine $record) => $record->active_ingredient),
                    TextEntry::make('dose')->label(__('fields.dose'))->placeholder('—')
                        ->state(fn (PrescriptionLine $record) => $record->doseLabel()),
                    TextEntry::make('method')->label(__('fields.treatment_method'))->placeholder('—'),
                    TextEntry::make('phi_days')->label(__('fields.phi_days'))->placeholder('—')->suffix(' '.__('fields.days_suffix')),
                    TextEntry::make('rei_hours')->label(__('fields.rei_hours'))->placeholder('—')->suffix(' '.__('fields.hours_suffix')),
                ]),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'view' => Pages\ViewPrescription::route('/{record}'),
            'edit' => Pages\EditPrescription::route('/{record}/edit'),
        ];
    }

    /** @return array<string, string> */
    public static function diagnosisOptions(Prescription $prescription): array
    {
        $case = HealthCase::query()->find($prescription->health_case_id);
        if ($case === null) {
            return [];
        }

        return $case->diagnoses()->where('status', '!=', 'ruled_out')->get()
            ->mapWithKeys(fn (Diagnosis $d) => [$d->id => HealthCaseResource::conditionName($case, $d->health_condition_id).' ('.$d->status->getLabel().')'])
            ->all();
    }

    /** Pesticides first, then fertilizers and other supplies. @return array<string, array<string, string>> */
    public static function productOptions(): array
    {
        $types = [ItemType::Pesticide, ItemType::Fertilizer, ItemType::Other];
        $items = InventoryItem::query()->where('is_active', true)->whereIn('type', array_map(fn (ItemType $t) => $t->value, $types))
            ->orderBy('name')->get();
        $groups = [];
        foreach ($types as $type) {
            $options = $items->where('type', $type)->mapWithKeys(fn (InventoryItem $i) => [
                $i->id => $i->active_ingredient ? "{$i->name} · {$i->active_ingredient}" : $i->name,
            ])->all();
            if ($options !== []) {
                $groups[$type->getLabel()] = $options;
            }
        }

        return $groups;
    }

    public static function scheduleText(Prescription $prescription): string
    {
        $start = $prescription->starts_on->translatedFormat('j M Y');
        if ($prescription->applications <= 1) {
            return __('fields.schedule_once', ['date' => $start]);
        }

        return __('fields.schedule_repeat', ['count' => $prescription->applications, 'days' => $prescription->interval_days, 'date' => $start]);
    }

    public static function timezone(Prescription $prescription): string
    {
        return $prescription->farm?->timezone ?: (string) config('app.timezone');
    }
}

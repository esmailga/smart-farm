<?php

namespace App\Filament\Org\Resources\HealthCaseResource\Pages;

use App\Domains\Farms\Models\Farm;
use App\Domains\Health\Enums\CaseOutcome;
use App\Domains\Health\Enums\CasePriority;
use App\Domains\Health\Enums\CaseSeverity;
use App\Domains\Health\Enums\DiagnosisConfidence;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Services\HealthCases;
use App\Domains\Health\Services\KnowledgeBase;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Filament\Org\Actions\RequestOnSiteVisitAction;
use App\Filament\Org\Resources\HealthCaseResource;
use App\Filament\Org\Resources\LabTestResource\RequestTestAction;
use App\Support\Uploads\ImageUse;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * One case: what was reported, the doctor's examinations, diagnoses and lab samples.
 * The header actions follow the workflow: examine → diagnose → (lab) → close.
 */
class ViewHealthCase extends ViewRecord
{
    protected static string $resource = HealthCaseResource::class;

    public function getTitle(): string
    {
        /** @var HealthCase $case */
        $case = $this->getRecord();

        return __('resources.health_case.singular').' '.$case->reference();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('examine')
                ->label(__('actions.examine'))
                ->icon(Heroicon::OutlinedMagnifyingGlass)
                ->visible(fn (HealthCase $record) => Gate::allows('examine', $record))
                ->modalWidth('2xl')
                ->schema(fn (HealthCase $record) => [
                    DatePicker::make('examined_on')->label(__('fields.examined_on'))->default(fn () => static::farm($record)->today())->maxDate(fn () => static::farm($record)->today())->required(),
                    Select::make('severity')->label(__('fields.severity'))->options(CaseSeverity::class)
                        ->default($record->severity)->required(),
                    TextInput::make('percent_affected')->label(__('fields.percent_affected'))->integer()->minValue(0)->maxValue(100)->suffix('%'),
                    Select::make('symptom_ids')->label(__('fields.symptoms_seen'))->multiple()->searchable()
                        ->options(fn () => app(KnowledgeBase::class)->symptomOptionsByPart($record->organization_id)),
                    Textarea::make('notes')->label(__('fields.notes'))->rows(3)->maxLength(5000),
                    ImageUse::CasePhoto->prepare(FileUpload::make('photos'))->label(__('fields.photos'))->multiple()
                        ->maxFiles(HealthCases::MAX_PHOTOS)->maxSize(HealthCases::MAX_PHOTO_KB)->storeFiles(false),
                ])
                ->action(function (HealthCase $record, array $data): void {
                    $data['severity'] = $data['severity'] instanceof CaseSeverity ? $data['severity']->value : $data['severity'];
                    static::guard(fn () => app(HealthCases::class)->examine($record, auth()->user(), $data, array_values($data['photos'] ?? [])));
                    Notification::make()->success()->title(__('messages.examination_saved'))->send();
                    $this->refreshPage();
                }),

            Action::make('diagnose')
                ->label(__('actions.diagnose'))
                ->icon(Heroicon::OutlinedClipboardDocumentCheck)
                ->color('success')
                ->visible(fn (HealthCase $record) => Gate::allows('examine', $record))
                ->schema(fn (HealthCase $record) => [
                    Select::make('health_condition_id')->label(__('fields.condition'))->required()->searchable()
                        ->options(fn () => static::conditionOptions($record)),
                    Select::make('confidence')->label(__('fields.confidence'))->options(DiagnosisConfidence::class)
                        ->default(DiagnosisConfidence::Medium)->required(),
                    Toggle::make('confirmed')->label(__('fields.confirm_now'))->helperText(__('fields.confirm_now_help')),
                    Textarea::make('notes')->label(__('fields.notes'))->rows(3)->maxLength(5000),
                ])
                ->action(function (HealthCase $record, array $data): void {
                    $confidence = $data['confidence'] instanceof DiagnosisConfidence ? $data['confidence'] : DiagnosisConfidence::from($data['confidence']);
                    static::guard(fn () => app(HealthCases::class)->diagnose($record, auth()->user(), $data['health_condition_id'], $confidence, $data['notes'] ?? null, (bool) ($data['confirmed'] ?? false)));
                    Notification::make()->success()->title(__('messages.diagnosis_saved'))->send();
                    $this->refreshPage();
                }),

            RequestTestAction::make($this->getRecord())->after(fn () => $this->refreshPage()),

            RequestOnSiteVisitAction::make(ProfessionalType::Doctor, healthCase: $this->getRecord()),

            Action::make('assign')
                ->label(__('actions.assign_doctor'))
                ->icon(Heroicon::OutlinedUserPlus)
                ->visible(fn (HealthCase $record) => $record->status->isActive() && Gate::allows('update', $record))
                ->fillForm(fn (HealthCase $record) => ['assigned_to' => $record->assigned_to, 'priority' => $record->priority])
                ->schema(fn (HealthCase $record) => [
                    Select::make('assigned_to')->label(__('fields.doctor'))->placeholder(__('fields.no_doctor'))
                        ->options(fn () => app(HealthCases::class)->doctors(static::farm($record))->pluck('name', 'id')->all())
                        ->live()
                        ->helperText(fn ($state) => filled($state) && ! app(HealthCases::class)->canWorkCases((string) $state, static::farm($record))
                            ? __('messages.doctor_cannot_work_cases') : null),
                    Select::make('priority')->label(__('fields.priority'))->options(CasePriority::class)->required(),
                ])
                ->action(function (HealthCase $record, array $data): void {
                    $priority = $data['priority'] instanceof CasePriority ? $data['priority'] : CasePriority::from($data['priority']);
                    static::guard(fn () => app(HealthCases::class)->assign($record, $data['assigned_to'] ?: null, $priority));
                    Notification::make()->success()->title(__('messages.saved'))->send();
                    $this->refreshPage();
                }),
            Action::make('close')
                ->label(__('actions.close_case'))
                ->icon(Heroicon::OutlinedCheckCircle)
                ->visible(fn (HealthCase $record) => $record->status->isActive() && Gate::allows('update', $record))
                ->schema([
                    Select::make('outcome')->label(__('fields.outcome'))->options(CaseOutcome::class)->required(),
                    Textarea::make('closing_note')->label(__('fields.closing_note'))->rows(3)->maxLength(5000),
                ])
                ->action(function (HealthCase $record, array $data): void {
                    $outcome = $data['outcome'] instanceof CaseOutcome ? $data['outcome'] : CaseOutcome::from($data['outcome']);
                    app(HealthCases::class)->close($record, auth()->user(), $outcome, $data['closing_note'] ?? null);
                    Notification::make()->success()->title(__('messages.case_closed'))->send();
                    $this->refreshPage();
                }),
            Action::make('reopen')
                ->label(__('actions.reopen_case'))
                ->icon(Heroicon::OutlinedArrowPath)
                ->requiresConfirmation()
                ->visible(fn (HealthCase $record) => ! $record->status->isActive() && Gate::allows('update', $record))
                ->action(function (HealthCase $record): void {
                    app(HealthCases::class)->reopen($record);
                    $this->refreshPage();
                }),
        ];
    }

    /**
     * Conditions for the case's crop, the symptom checker's suggestions first.
     *
     * @return array<string, array<string, string>>
     */
    public static function conditionOptions(HealthCase $case): array
    {
        $knowledge = app(KnowledgeBase::class);
        $suggested = [];
        foreach (HealthCaseResource::suggestions($case, 8) as $result) {
            $suggested[$result['condition']->rootId()] = __('fields.suggestion', ['name' => $result['condition']->name, 'score' => $result['score']]);
        }
        $all = $knowledge->conditions($case->organization_id, $case->crop_id)
            ->reject(fn ($c, string $id) => isset($suggested[$id]))
            ->map(fn ($c) => $c->name)->sort()->all();

        return array_filter([
            __('fields.suggested_conditions') => $suggested,
            __('fields.all_conditions') => $all,
        ]);
    }

    /**
     * Runs a workflow step; a rule it breaks is shown as a notification and the modal stays open.
     */
    public static function guard(callable $step): mixed
    {
        try {
            return $step();
        } catch (ValidationException $e) {
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();
            throw new Halt;
        }
    }

    private function refreshPage(): void
    {
        $this->redirect(HealthCaseResource::getUrl('view', ['record' => $this->getRecord()]));
    }

    private static function farm(HealthCase $case): Farm
    {
        return Farm::query()->findOrFail($case->farm_id);
    }
}

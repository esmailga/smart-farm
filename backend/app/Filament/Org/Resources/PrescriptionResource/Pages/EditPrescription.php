<?php

namespace App\Filament\Org\Resources\PrescriptionResource\Pages;

use App\Domains\Health\Enums\PrescriptionStatus;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\Prescription;
use App\Domains\Health\Models\Treatment;
use App\Domains\Health\Models\TreatmentLine;
use App\Domains\Health\Services\KnowledgeBase;
use App\Domains\Inventory\Enums\ItemType;
use App\Domains\Inventory\Models\InventoryItem;
use App\Filament\Org\Resources\PrescriptionResource;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;

/** A draft prescription; signed versions are read on the view page. */
class EditPrescription extends EditRecord
{
    protected static string $resource = PrescriptionResource::class;

    public static function canAccess(array $parameters = []): bool
    {
        $record = $parameters['record'] ?? null;

        return parent::canAccess($parameters)
            && (! $record instanceof Prescription || ($record->status === PrescriptionStatus::Draft && PrescriptionActions::canPrescribe($record)));
    }

    public function mount(int|string $record): void
    {
        parent::mount($record);
        /** @var Prescription $prescription */
        $prescription = $this->getRecord();
        abort_unless($prescription->status === PrescriptionStatus::Draft && PrescriptionActions::canPrescribe($prescription), 403);
    }

    public function getTitle(): string
    {
        /** @var Prescription $prescription */
        $prescription = $this->getRecord();

        return __('resources.prescription.singular')." \u{2066}".$prescription->reference()."\u{2069}";
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('from_knowledge_base')
                ->label(__('actions.fill_from_knowledge_base'))
                ->icon(Heroicon::OutlinedBookOpen)
                ->color('gray')
                ->schema([
                    Select::make('treatment_id')->label(__('fields.treatment'))->required()
                        ->options(fn () => collect($this->treatments())->mapWithKeys(fn (Treatment $t) => [$t->id => $t->name.' · '.$t->kind->getLabel()])->all()),
                ])
                ->action(function (array $data): void {
                    $this->save(shouldRedirect: false, shouldSendSavedNotification: false);
                    $this->addTreatment($data['treatment_id']);
                    $this->redirect(PrescriptionResource::getUrl('edit', ['record' => $this->getRecord()]));
                }),
            PrescriptionActions::sign(fn () => $this->save(shouldRedirect: false, shouldSendSavedNotification: false)),
        ];
    }

    protected function getRedirectUrl(): ?string
    {
        return PrescriptionResource::getUrl('edit', ['record' => $this->getRecord()]);
    }

    /** Treatments of the diagnosed condition (or of every diagnosis on the case). @return list<Treatment> */
    private function treatments(): array
    {
        /** @var Prescription $prescription */
        $prescription = $this->getRecord();
        $case = HealthCase::query()->findOrFail($prescription->health_case_id);
        $conditionIds = $case->diagnoses()->where('status', '!=', 'ruled_out')
            ->when($prescription->diagnosis_id, fn ($q) => $q->whereKey($prescription->diagnosis_id))
            ->pluck('health_condition_id');
        $conditions = app(KnowledgeBase::class)->conditions($case->organization_id)->only($conditionIds->all());

        return Treatment::query()->whereIn('health_condition_id', $conditions->pluck('id'))->orderBy('sort')->get()->all();
    }

    /** Adds the treatment's active ingredients for the case's crop, with a product from stock when one matches. */
    private function addTreatment(string $treatmentId): void
    {
        /** @var Prescription $prescription */
        $prescription = $this->getRecord();
        $treatment = collect($this->treatments())->firstWhere('id', $treatmentId);
        if (! $treatment) {
            return;
        }
        $case = HealthCase::query()->findOrFail($prescription->health_case_id);
        $lines = $treatment->lines()->get()->filter(fn (TreatmentLine $l) => $l->crop_id === null || $l->crop_id === $case->crop_id);
        // A crop-specific line replaces the general one for the same ingredient.
        $lines = $lines->sortBy(fn (TreatmentLine $l) => $l->crop_id === null ? 1 : 0)->unique(fn (TreatmentLine $l) => mb_strtolower($l->active_ingredient));
        $sort = (int) $prescription->lines()->max('sort');
        foreach ($lines as $line) {
            $item = InventoryItem::query()->where('is_active', true)->whereIn('type', [ItemType::Pesticide->value, ItemType::Fertilizer->value])
                ->where('active_ingredient', 'ilike', '%'.$line->active_ingredient.'%')->orderBy('name')->first();
            $prescription->lines()->create([
                'item_id' => $item?->id,
                'name' => $item?->name ?? $line->active_ingredient,
                'active_ingredient' => $line->active_ingredient,
                'dose' => $line->dose_min ?? $line->dose_max,
                'dose_unit' => $line->dose_unit,
                'method' => $line->method,
                'phi_days' => max((int) $line->phi_days, (int) $item?->phi_days) ?: null,
                'rei_hours' => $item?->rei_hours,
                'sort' => ++$sort,
            ]);
        }
        $repeats = (int) $lines->max('repeats');
        if ($repeats > $prescription->applications) {
            $prescription->update(['applications' => $repeats, 'interval_days' => max($prescription->interval_days, (int) $lines->max('interval_days'))]);
        }
        Notification::make()->success()->title(__('messages.treatment_added', ['count' => $lines->count()]))
            ->body(__('messages.check_doses_against_label'))->send();
    }
}

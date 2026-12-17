<?php

namespace App\Filament\Org\Resources\PrescriptionResource\Pages;

use App\Domains\Health\Enums\PrescriptionStatus;
use App\Domains\Health\Models\Prescription;
use App\Domains\Health\Services\Prescriptions;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use App\Filament\Org\Resources\PrescriptionResource;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

class ViewPrescription extends ViewRecord
{
    protected static string $resource = PrescriptionResource::class;

    /** The applications list shows who recorded each one. */
    protected function resolveRecord(int|string $key): Model
    {
        return parent::resolveRecord($key)->load('applicationRuns.recorder');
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
            Action::make('edit')
                ->label(__('actions.edit'))
                ->icon(Heroicon::OutlinedPencilSquare)
                ->visible(fn (Prescription $record) => $record->status === PrescriptionStatus::Draft && PrescriptionActions::canPrescribe($record))
                ->url(fn (Prescription $record) => PrescriptionResource::getUrl('edit', ['record' => $record])),
            PrescriptionActions::sign(),
            Action::make('new_version')
                ->label(__('actions.new_version'))
                ->icon(Heroicon::OutlinedDocumentDuplicate)
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription(__('actions.new_version_help'))
                ->visible(fn (Prescription $record) => $record->status === PrescriptionStatus::Signed && PrescriptionActions::canPrescribe($record))
                ->action(function (Prescription $record): void {
                    $copy = ViewHealthCase::guard(fn () => app(Prescriptions::class)->newVersion($record, auth()->user()));
                    $this->redirect(PrescriptionResource::getUrl('edit', ['record' => $copy]));
                }),
            PrescriptionActions::pdf('ar'),
            PrescriptionActions::pdf('en'),
            Action::make('cancel')
                ->label(__('actions.cancel_prescription'))
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription(__('actions.cancel_prescription_help'))
                ->visible(fn (Prescription $record) => in_array($record->status, [PrescriptionStatus::Signed, PrescriptionStatus::Draft], true)
                    && PrescriptionActions::canPrescribe($record))
                ->action(function (Prescription $record): void {
                    ViewHealthCase::guard(fn () => app(Prescriptions::class)->cancel($record));
                    Notification::make()->success()->title(__('messages.prescription_cancelled'))->send();
                    $this->redirect(PrescriptionResource::getUrl('view', ['record' => $record]));
                }),
        ];
    }
}

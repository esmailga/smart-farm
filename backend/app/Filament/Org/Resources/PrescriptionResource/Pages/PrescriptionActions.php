<?php

namespace App\Filament\Org\Resources\PrescriptionResource\Pages;

use App\Domains\Farms\Models\Farm;
use App\Domains\Health\Enums\PrescriptionStatus;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\Prescription;
use App\Domains\Health\Services\Prescriptions;
use App\Domains\Tasks\Services\TaskBoard;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use App\Filament\Org\Resources\PrescriptionResource;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/** Header actions shared by the edit and view pages of a prescription. */
class PrescriptionActions
{
    public static function canPrescribe(Prescription $prescription): bool
    {
        $case = HealthCase::query()->find($prescription->health_case_id);

        return $case !== null && Gate::allows('prescribe', $case);
    }

    /** @param \Closure(): void|null $before saves the form first on the edit page */
    public static function sign(?\Closure $before = null): Action
    {
        return Action::make('sign')
            ->label(__('actions.sign_prescription'))
            ->icon(Heroicon::OutlinedPencil)
            ->color('success')
            ->visible(fn (Prescription $record) => $record->status === PrescriptionStatus::Draft && static::canPrescribe($record))
            ->modalHeading(__('actions.sign_prescription'))
            ->modalSubmitActionLabel(__('actions.sign'))
            ->mountUsing(function (Prescription $record, ?Schema $schema) use ($before): void {
                if ($before) {
                    $before(); // so the warning is about what is on the screen
                }
                $schema?->fill();
            })
            ->schema(fn (Prescription $record) => [
                PrescriptionResource::overlapWarning(),
                Text::make(__('fields.signing_as', ['name' => auth()->user()->name, 'time' => now()->timezone(PrescriptionResource::timezone($record))->translatedFormat('j M Y H:i')])),
                Text::make(__('fields.sign_creates_tasks', ['schedule' => PrescriptionResource::scheduleText($record)])),
                Select::make('assignees')->label(__('fields.who_applies'))->multiple()
                    ->helperText(__('fields.who_applies_help'))
                    ->options(fn () => app(TaskBoard::class)->workers(Farm::query()->findOrFail($record->farm_id))->pluck('name', 'id')->all()),
            ])
            ->action(function (Prescription $record, array $data, $livewire) use ($before): void {
                if ($before) {
                    $before();
                }
                ViewHealthCase::guard(fn () => app(Prescriptions::class)->sign($record->refresh(), auth()->user(), array_values($data['assignees'] ?? [])));
                Notification::make()->success()->title(__('messages.prescription_signed'))->send();
                $livewire->redirect(PrescriptionResource::getUrl('view', ['record' => $record]));
            });
    }

    /** The signed prescription as a PDF, in Arabic or English whatever the screen language. */
    public static function pdf(string $language): Action
    {
        return Action::make('pdf_'.$language)
            ->label($language === 'ar' ? __('actions.pdf_arabic') : __('actions.pdf_english'))
            ->icon(Heroicon::OutlinedDocumentArrowDown)
            ->color('gray')
            ->visible(fn (Prescription $record) => $record->signed_at !== null)
            ->url(fn (Prescription $record) => route('farms.prescriptions.pdf', [$record->farm_id, $record->id, 'language' => $language]))
            ->openUrlInNewTab();
    }
}

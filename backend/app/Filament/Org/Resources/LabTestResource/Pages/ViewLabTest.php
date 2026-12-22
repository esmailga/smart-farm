<?php

namespace App\Filament\Org\Resources\LabTestResource\Pages;

use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Models\LabTestFile;
use App\Domains\Analysis\Services\LabTests;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use App\Filament\Org\Resources\LabTestResource;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

class ViewLabTest extends ViewRecord
{
    protected static string $resource = LabTestResource::class;

    public function getTitle(): string
    {
        /** @var LabTest $test */
        $test = $this->getRecord();

        // The marks around the place keep an Arabic name from reordering the date in English, and the reverse.
        return $test->kind->getLabel()." · \u{2068}".$test->place()."\u{2069} · ".$test->sampled_on->translatedFormat('j F Y');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('review')
                ->label(fn (LabTest $record) => $record->reviewed_at ? __('actions.change_advice') : __('actions.write_advice'))
                ->icon(Heroicon::OutlinedClipboardDocumentCheck)
                ->visible(fn (LabTest $record) => Gate::allows('review', $record))
                ->fillForm(fn (LabTest $record) => ['advice' => $record->advice])
                ->schema([Textarea::make('advice')->label(__('fields.advice'))->rows(6)->maxLength(5000)->required()])
                ->action(function (LabTest $record, array $data): void {
                    ViewHealthCase::guard(fn () => app(LabTests::class)->review($record, auth()->user(), $data['advice']));
                    Notification::make()->success()->title(__('messages.saved'))->send();
                    $this->redirect(LabTestResource::getUrl('view', ['record' => $record]));
                }),
            Action::make('report')->label(__('actions.open_report'))->icon(Heroicon::OutlinedDocumentText)->color('gray')
                ->visible(fn (LabTest $record) => $record->files->contains('type', LabTestFile::REPORT))
                ->url(fn (LabTest $record) => route('farms.lab-test-files.show', [$record->farm_id, $record->files->firstWhere('type', LabTestFile::REPORT)?->id]), shouldOpenInNewTab: true),
            EditAction::make()->label(__('actions.enter_results')),
        ];
    }
}

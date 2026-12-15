<?php

namespace App\Filament\Org\Resources\HealthCaseResource\RelationManagers;

use App\Domains\Health\Enums\SampleType;
use App\Domains\Health\Models\Diagnosis;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\LabSample;
use App\Domains\Health\Services\HealthCases;
use App\Filament\Org\Resources\HealthCaseResource;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/** Samples sent to a laboratory and their results (text and the lab's file). */
class LabSamplesRelationManager extends RelationManager
{
    protected static string $relationship = 'labSamples';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('fields.lab_samples');
    }

    public function table(Table $table): Table
    {
        /** @var HealthCase $case */
        $case = $this->getOwnerRecord();

        return $table
            ->modelLabel(__('fields.lab_sample'))
            ->pluralModelLabel(__('fields.lab_samples'))
            ->modifyQueryUsing(fn ($query) => $query->with('diagnosis'))
            ->columns([
                TextColumn::make('sample_type')->label(__('fields.sample_type'))->badge()->color('gray'),
                TextColumn::make('collected_on')->label(__('fields.collected_on'))->date(),
                TextColumn::make('lab_name')->label(__('fields.lab_name'))->placeholder('—')
                    ->description(fn (LabSample $record) => $record->reference),
                TextColumn::make('diagnosis.health_condition_id')->label(__('fields.to_confirm'))->placeholder('—')
                    ->formatStateUsing(fn (?string $state) => $state ? HealthCaseResource::conditionName($case, $state) : null),
                TextColumn::make('result_on')->label(__('fields.result_on'))->date()->placeholder(__('fields.awaiting_result')),
                TextColumn::make('result')->label(__('fields.result'))->limit(80)->wrap()->placeholder('—'),
            ])
            ->headerActions([
                Action::make('add_sample')
                    ->label(__('actions.add_lab_sample'))
                    ->icon(Heroicon::OutlinedBeaker)
                    ->visible(fn () => Gate::allows('examine', $case))
                    ->schema([
                        Select::make('sample_type')->label(__('fields.sample_type'))->options(SampleType::class)->required(),
                        DatePicker::make('collected_on')->label(__('fields.collected_on'))->default(now())->maxDate(now())->required(),
                        TextInput::make('lab_name')->label(__('fields.lab_name'))->maxLength(255),
                        TextInput::make('reference')->label(__('fields.lab_reference'))->maxLength(64),
                        DatePicker::make('sent_on')->label(__('fields.sent_on'))->maxDate(now()),
                        Select::make('diagnosis_id')->label(__('fields.to_confirm'))
                            ->options(fn () => $case->diagnoses()->get()
                                ->mapWithKeys(fn (Diagnosis $d) => [$d->id => HealthCaseResource::conditionName($case, $d->health_condition_id)])->all()),
                    ])
                    ->action(function (array $data) use ($case): void {
                        $data['sample_type'] = $data['sample_type'] instanceof SampleType ? $data['sample_type']->value : $data['sample_type'];
                        ViewHealthCase::guard(fn () => app(HealthCases::class)->addLabSample($case, auth()->user(), $data));
                    }),
            ])
            ->recordActions([
                Action::make('result')
                    ->label(__('actions.record_result'))
                    ->icon(Heroicon::OutlinedDocumentCheck)
                    ->visible(fn () => Gate::allows('examine', $case))
                    ->fillForm(fn (LabSample $record) => ['result_on' => $record->result_on ?? now(), 'result' => $record->result])
                    ->schema([
                        DatePicker::make('result_on')->label(__('fields.result_on'))->maxDate(now())->required(),
                        Textarea::make('result')->label(__('fields.result'))->rows(4)->maxLength(5000)->required(),
                        FileUpload::make('file')->label(__('fields.result_file'))->storeFiles(false)
                            ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp'])->maxSize(HealthCases::MAX_PHOTO_KB),
                    ])
                    ->action(function (LabSample $record, array $data): void {
                        $file = $data['file'] ?? null;
                        ViewHealthCase::guard(fn () => app(HealthCases::class)->recordLabResult($record, $data, is_array($file) ? (array_values($file)[0] ?? null) : $file));
                    }),
                Action::make('download')
                    ->label(__('actions.download'))
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->color('gray')
                    ->visible(fn (LabSample $record) => $record->result_path !== null && Gate::allows('view', $case))
                    ->action(fn (LabSample $record) => Storage::disk($record->result_disk)->download($record->result_path, $record->result_name)),
            ])
            ->defaultSort('collected_on', 'desc')
            ->emptyStateHeading(__('fields.no_lab_samples'));
    }
}

<?php

namespace App\Filament\Org\Resources\HealthCaseResource\RelationManagers;

use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\Prescription;
use App\Domains\Health\Models\PrescriptionLine;
use App\Domains\Health\Services\Prescriptions;
use App\Filament\Org\Resources\PrescriptionResource;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/** Versions of the case's prescription, newest first. */
class PrescriptionsRelationManager extends RelationManager
{
    protected static string $relationship = 'prescriptions';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('resources.prescription.plural');
    }

    public function table(Table $table): Table
    {
        /** @var HealthCase $case */
        $case = $this->getOwnerRecord();

        return $table
            ->modelLabel(__('resources.prescription.singular'))
            ->pluralModelLabel(__('resources.prescription.plural'))
            ->modifyQueryUsing(fn ($query) => $query->with(['lines', 'applicationRuns']))
            ->columns([
                TextColumn::make('version')->label(__('fields.version'))->formatStateUsing(fn (int $state) => 'v'.$state),
                TextColumn::make('status')->label(__('fields.status'))->badge(),
                TextColumn::make('products')->label(__('fields.prescription_lines'))->listWithLineBreaks()->limitList(3)
                    ->state(fn (Prescription $record) => $record->lines->map(fn (PrescriptionLine $l) => trim($l->name.' '.($l->doseLabel() ?? '')))->all()),
                TextColumn::make('schedule')->label(__('fields.schedule'))->wrap()
                    ->state(fn (Prescription $record) => PrescriptionResource::scheduleText($record)),
                TextColumn::make('progress')->label(__('fields.applications'))
                    ->state(fn (Prescription $record) => $record->applicationRuns->isEmpty() ? '—'
                        : $record->applicationRuns->where('status.value', 'done')->count().' / '.$record->applicationRuns->where('status.value', '!=', 'cancelled')->count()),
                TextColumn::make('signed_name')->label(__('fields.signed'))->placeholder('—')
                    ->description(fn (Prescription $record) => $record->signed_at?->translatedFormat('j M Y')),
            ])
            ->headerActions([
                Action::make('prescribe')
                    ->label(__('actions.write_prescription'))
                    ->icon(Heroicon::OutlinedDocumentPlus)
                    ->visible(fn () => Gate::allows('prescribe', $case) && ! $case->prescriptions()->whereIn('status', ['draft', 'signed'])->exists())
                    ->action(function () use ($case): void {
                        $draft = app(Prescriptions::class)->draft($case, auth()->user());
                        $this->redirect(PrescriptionResource::getUrl('edit', ['record' => $draft]));
                    }),
            ])
            ->recordUrl(fn (Prescription $record) => PrescriptionResource::getUrl('view', ['record' => $record]))
            ->emptyStateHeading(__('fields.no_prescriptions'));
    }
}

<?php

namespace App\Filament\Org\Resources\HealthCaseResource\RelationManagers;

use App\Domains\Health\Enums\DiagnosisStatus;
use App\Domains\Health\Models\Diagnosis;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Services\HealthCases;
use App\Filament\Org\Resources\HealthCaseResource;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Diagnoses of the case. A diagnosis stays provisional until the doctor confirms it
 * (often after a lab result) or rules it out.
 */
class DiagnosesRelationManager extends RelationManager
{
    protected static string $relationship = 'diagnoses';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('fields.diagnoses');
    }

    public function table(Table $table): Table
    {
        /** @var HealthCase $case */
        $case = $this->getOwnerRecord();

        return $table
            ->modelLabel(__('fields.diagnosis'))
            ->pluralModelLabel(__('fields.diagnoses'))
            ->modifyQueryUsing(fn ($query) => $query->with('doctor'))
            ->columns([
                TextColumn::make('health_condition_id')->label(__('fields.condition'))->weight('bold')
                    ->formatStateUsing(fn (string $state) => HealthCaseResource::conditionName($case, $state)),
                TextColumn::make('status')->label(__('fields.status'))->badge(),
                TextColumn::make('confidence')->label(__('fields.confidence'))->badge()->color('gray'),
                TextColumn::make('notes')->label(__('fields.notes'))->limit(80)->wrap()->placeholder('—'),
                TextColumn::make('doctor.name')->label(__('fields.doctor'))->placeholder('—'),
                TextColumn::make('created_at')->label(__('fields.date'))->date(),
            ])
            ->recordActions([
                $this->decision('confirm', DiagnosisStatus::Confirmed, Heroicon::OutlinedCheckBadge, 'success'),
                $this->decision('rule_out', DiagnosisStatus::RuledOut, Heroicon::OutlinedXCircle, 'danger'),
            ])
            ->defaultSort('created_at', 'desc')
            ->emptyStateHeading(__('fields.not_diagnosed'));
    }

    private function decision(string $name, DiagnosisStatus $status, Heroicon $icon, string $color): Action
    {
        return Action::make($name)
            ->label($status === DiagnosisStatus::Confirmed ? __('actions.confirm_diagnosis') : __('actions.rule_out'))
            ->icon($icon)->color($color)
            ->visible(fn (Diagnosis $record) => $record->status !== $status && Gate::allows('examine', $this->getOwnerRecord()))
            ->schema([Textarea::make('note')->label(__('fields.notes'))->rows(2)->maxLength(2000)])
            ->action(fn (Diagnosis $record, array $data) => app(HealthCases::class)->decide($record, auth()->user(), $status, $data['note'] ?? null));
    }
}

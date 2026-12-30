<?php

namespace App\Filament\Admin\Resources\OrganizationResource\RelationManagers;

use App\Domains\Health\Enums\CaseStatus;
use App\Domains\Health\Models\HealthCase;
use App\Filament\Admin\Resources\ClientHealthCaseResource;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Read-only list of an organization's health cases and prescriptions. */
class HealthCasesRelationManager extends RelationManager
{
    protected static string $relationship = 'healthCases';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('resources.health_case.plural');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withoutGlobalScopes()->whereNull('deleted_at')->with('farm')->withCount(['diagnoses', 'prescriptions']))
            ->columns([
                TextColumn::make('number')->label(__('fields.case_number'))->formatStateUsing(fn (HealthCase $record) => $record->reference())->sortable(),
                TextColumn::make('farm.name')->label(__('fields.farm')),
                TextColumn::make('status')->label(__('fields.status'))->badge(),
                TextColumn::make('severity')->label(__('fields.severity'))->badge(),
                TextColumn::make('diagnoses_count')->label(__('fields.diagnoses_count')),
                TextColumn::make('prescriptions_count')->label(__('resources.prescription.plural')),
                TextColumn::make('opened_at')->label(__('fields.reported_at'))->dateTime()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('fields.status'))->options(CaseStatus::class),
            ])
            ->recordActions([
                Action::make('view')->label(__('actions.view'))->icon(Heroicon::OutlinedEye)
                    ->url(fn (HealthCase $record) => ClientHealthCaseResource::getUrl('view', ['record' => $record])),
            ])
            ->defaultSort('opened_at', 'desc');
    }
}

<?php

namespace App\Filament\Admin\Resources\OrganizationResource\RelationManagers;

use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Models\LabTest;
use App\Filament\Admin\Resources\ClientLabTestResource;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Read-only list of an organization's soil, water, and leaf tests. */
class LabTestsRelationManager extends RelationManager
{
    protected static string $relationship = 'labTests';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('resources.lab_test.plural');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withoutGlobalScopes()->whereNull('deleted_at')->with(['farm', 'landUnit', 'source'])->withCount('results'))
            ->columns([
                TextColumn::make('kind')->label(__('fields.test_kind'))->badge(),
                TextColumn::make('farm.name')->label(__('fields.farm')),
                TextColumn::make('place')->label(__('fields.place'))->state(fn (LabTest $record) => $record->place()),
                TextColumn::make('results_count')->label(__('sections.test_results')),
                TextColumn::make('sampled_on')->label(__('fields.sampled_on'))->date()->placeholder('—')->sortable(),
            ])
            ->filters([
                SelectFilter::make('kind')->label(__('fields.test_kind'))->options(AnalysisKind::class),
            ])
            ->recordActions([
                Action::make('view')->label(__('actions.view'))->icon(Heroicon::OutlinedEye)
                    ->url(fn (LabTest $record) => ClientLabTestResource::getUrl('view', ['record' => $record])),
            ])
            ->defaultSort('sampled_on', 'desc');
    }
}

<?php

namespace App\Filament\Org\Resources\HealthCaseResource\RelationManagers;

use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\HealthCaseExamination;
use App\Filament\Org\Resources\HealthCaseResource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** The doctor's visits to the case; added with the Examine action of the page. */
class ExaminationsRelationManager extends RelationManager
{
    protected static string $relationship = 'examinations';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('fields.examinations');
    }

    public function table(Table $table): Table
    {
        /** @var HealthCase $case */
        $case = $this->getOwnerRecord();

        return $table
            ->modelLabel(__('fields.examination'))
            ->pluralModelLabel(__('fields.examinations'))
            ->modifyQueryUsing(fn ($query) => $query->with(['examiner', 'photos']))
            ->columns([
                TextColumn::make('examined_on')->label(__('fields.examined_on'))->date(),
                TextColumn::make('severity')->label(__('fields.severity'))->badge(),
                TextColumn::make('percent_affected')->label(__('fields.percent_affected'))->suffix('%')->placeholder('—'),
                TextColumn::make('symptoms')->label(__('fields.symptoms_seen'))->badge()->color('warning')->limitList(4)->placeholder('—')
                    ->state(fn (HealthCaseExamination $record) => HealthCaseResource::symptomNames($case, examinationId: $record->id)),
                TextColumn::make('notes')->label(__('fields.notes'))->limit(80)->wrap()->placeholder('—'),
                ImageColumn::make('photo_urls')->label(__('fields.photos'))->stacked()->limit(3)->imageHeight(36)
                    ->state(fn (HealthCaseExamination $record) => $record->photos
                        ->map(fn ($p) => route('farms.case-photos.show', [$case->farm_id, $p->id]))->all()),
                TextColumn::make('examiner.name')->label(__('fields.examined_by'))->placeholder('—'),
            ])
            ->defaultSort('examined_on', 'desc')
            ->emptyStateHeading(__('fields.no_examinations'));
    }
}

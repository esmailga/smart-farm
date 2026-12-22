<?php

namespace App\Filament\Engineer\Widgets;

use App\Domains\Health\Enums\CaseStatus;
use App\Domains\Health\Models\HealthCase;
use App\Filament\Org\Resources\HealthCaseResource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/** Reported cases nobody has examined yet, urgent first. The engineer follows them; a doctor handles them. */
class NewCases extends TableWidget
{
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    /** @return Builder<HealthCase> */
    public static function cases(): Builder
    {
        return HealthCaseResource::getEloquentQuery()->where('status', CaseStatus::Open->value);
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('app.engineer_stats.cases_heading'))
            ->query(fn (): Builder => static::cases()->with(['farm', 'landUnit', 'doctor'])->withCount('plants')
                ->orderByRaw("CASE WHEN priority = 'urgent' THEN 0 ELSE 1 END")->orderBy('opened_at'))
            ->columns([
                TextColumn::make('number')->label(__('fields.case_number'))->formatStateUsing(fn (int $state) => '#'.$state),
                TextColumn::make('severity')->label(__('fields.severity'))->badge(),
                TextColumn::make('priority')->label(__('fields.priority'))->badge(),
                TextColumn::make('farm.name')->label(__('fields.farm')),
                TextColumn::make('place')->label(__('fields.place'))->state(fn (HealthCase $record) => HealthCaseResource::place($record)),
                TextColumn::make('doctor.name')->label(__('fields.doctor'))->placeholder(__('fields.no_doctor')),
                TextColumn::make('opened_at')->label(__('fields.reported_at'))->since(),
            ])
            ->recordUrl(fn (HealthCase $record) => HealthCaseResource::getUrl('view', ['record' => $record]))
            ->paginated([10, 25])
            ->emptyStateHeading(__('app.engineer_stats.no_cases'));
    }
}

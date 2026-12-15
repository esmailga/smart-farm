<?php

namespace App\Filament\Doctor\Widgets;

use App\Domains\Health\Models\HealthCase;
use App\Filament\Org\Resources\HealthCaseResource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/** Active cases that are the doctor's or nobody's yet, urgent first. */
class MyCases extends TableWidget
{
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        $userId = auth()->id();

        return $table
            ->heading(__('app.doctor_stats.cases_to_handle'))
            ->query(fn (): Builder => HealthCase::query()->whereIn('farm_id', array_keys(HealthCaseResource::visibleFarms()))->active()
                ->where(fn ($q) => $q->where('assigned_to', $userId)->orWhereNull('assigned_to'))
                ->with(['farm', 'landUnit'])->withCount('plants')
                ->orderByRaw("CASE WHEN priority = 'urgent' THEN 0 ELSE 1 END")->orderBy('opened_at'))
            ->columns([
                TextColumn::make('number')->label(__('fields.case_number'))->formatStateUsing(fn (int $state) => '#'.$state),
                TextColumn::make('status')->label(__('fields.status'))->badge(),
                TextColumn::make('severity')->label(__('fields.severity'))->badge(),
                TextColumn::make('priority')->label(__('fields.priority'))->badge(),
                TextColumn::make('farm.name')->label(__('fields.farm')),
                TextColumn::make('place')->label(__('fields.place'))->state(fn (HealthCase $record) => HealthCaseResource::place($record)),
                TextColumn::make('assigned_to')->label(__('fields.doctor'))
                    ->formatStateUsing(fn (?string $state) => $state === $userId ? __('app.doctor_stats.me') : null)->placeholder(__('fields.no_doctor')),
                TextColumn::make('opened_at')->label(__('fields.reported_at'))->since(),
            ])
            ->recordUrl(fn (HealthCase $record) => HealthCaseResource::getUrl('view', ['record' => $record]))
            ->paginated([10, 25])
            ->emptyStateHeading(__('app.doctor_stats.nothing_waiting'));
    }
}

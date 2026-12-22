<?php

namespace App\Filament\Engineer\Widgets;

use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Filament\Concerns\CalendarSchema;
use App\Filament\Org\Resources\FertilizationPlanResource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/** Plans in use that were never approved, or were changed since; approved from here. */
class PlansToApprove extends TableWidget
{
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    /** @return Builder<FertilizationPlan> */
    public static function plans(): Builder
    {
        return FertilizationPlanResource::getEloquentQuery()->where('is_active', true)
            ->where(fn (Builder $q) => $q->whereNull('approved_at')->orWhereNotNull('changed_after_approval_at'));
    }

    public function table(Table $table): Table
    {
        $crops = CalendarSchema::crops();

        return $table
            ->heading(__('app.engineer_stats.plans_heading'))
            ->query(fn (): Builder => static::plans()->with('farm')->withCount('lines')->orderBy('created_at'))
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))
                    ->description(fn (FertilizationPlan $record) => $record->farm?->name),
                TextColumn::make('crop_id')->label(__('fields.crop'))->formatStateUsing(fn (?string $state) => $crops[$state] ?? ''),
                TextColumn::make('lines_count')->label(__('fields.plan_lines')),
                TextColumn::make('approval')->label(__('fields.approval'))->badge()
                    ->state(fn (FertilizationPlan $record) => __('enums.approval_state.'.$record->approvalState()))
                    ->color(fn (FertilizationPlan $record) => $record->approvalState() === 'changed' ? 'warning' : 'gray'),
            ])
            ->recordActions([FertilizationPlanResource::approveAction()])
            ->recordUrl(fn (FertilizationPlan $record) => FertilizationPlanResource::getUrl('edit', ['record' => $record]))
            ->paginated([10, 25])
            ->emptyStateHeading(__('app.engineer_stats.no_plans'));
    }
}

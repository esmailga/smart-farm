<?php

namespace App\Filament\Engineer\Widgets;

use App\Filament\Org\Resources\FertilizationPlanResource;
use App\Filament\Org\Resources\HealthCaseResource;
use App\Filament\Org\Resources\TaskResource;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Counts the engineer acts on; each matches a list below it. */
class WorkSummary extends StatsOverviewWidget
{
    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected function getStats(): array
    {
        $today = today()->toDateString();

        return [
            Stat::make(__('app.engineer_stats.overdue_tasks'), TasksDue::tasks()->where('due_on', '<', $today)->count())
                ->color('danger')->url(TaskResource::getUrl('index')),
            Stat::make(__('app.engineer_stats.tasks_this_week'), TasksDue::tasks()->where('due_on', '>=', $today)->count())
                ->color('warning')->url(TaskResource::getUrl('index')),
            Stat::make(__('app.engineer_stats.plans_to_approve'), PlansToApprove::plans()->count())
                ->color('primary')->url(FertilizationPlanResource::getUrl('index')),
            Stat::make(__('app.engineer_stats.new_cases'), NewCases::cases()->count())
                ->color('danger')->url(HealthCaseResource::getUrl('index')),
        ];
    }
}

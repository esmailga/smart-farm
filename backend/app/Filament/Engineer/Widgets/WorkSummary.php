<?php

namespace App\Filament\Engineer\Widgets;

use App\Filament\Org\Resources\FertilizationPlanResource;
use App\Filament\Org\Resources\HealthCaseResource;
use App\Filament\Org\Resources\TaskResource;
use App\Support\Filament\Tile;
use Filament\Widgets\StatsOverviewWidget;

/** Counts the engineer acts on; each matches a list below it. */
class WorkSummary extends StatsOverviewWidget
{
    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected function getStats(): array
    {
        $today = tenant()->today()->toDateString();

        return [
            Tile::make(__('app.engineer_stats.overdue_tasks'), TasksDue::tasks()->where('due_on', '<', $today)->count(), 'danger', TaskResource::getUrl('index')),
            Tile::make(__('app.engineer_stats.tasks_this_week'), TasksDue::tasks()->where('due_on', '>=', $today)->count(), 'warning', TaskResource::getUrl('index')),
            Tile::make(__('app.engineer_stats.plans_to_approve'), PlansToApprove::plans()->count(), 'primary', FertilizationPlanResource::getUrl('index')),
            Tile::make(__('app.engineer_stats.new_cases'), NewCases::cases()->count(), 'danger', HealthCaseResource::getUrl('index')),
        ];
    }
}

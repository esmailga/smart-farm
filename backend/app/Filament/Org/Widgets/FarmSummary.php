<?php

namespace App\Filament\Org\Widgets;

use App\Filament\Engineer\Widgets\NewCases;
use App\Filament\Engineer\Widgets\TasksDue;
use App\Filament\Org\Resources\FarmResource;
use App\Filament\Org\Resources\HealthCaseResource;
use App\Filament\Org\Resources\TaskResource;
use App\Support\Filament\Tile;
use Filament\Widgets\StatsOverviewWidget;

/** Counts on the organization's first page; each opens its list. */
class FarmSummary extends StatsOverviewWidget
{
    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected function getStats(): array
    {
        $today = tenant()->today()->toDateString();
        $stats = [];
        if (TaskResource::manageableFarms() !== []) {
            $overdue = TasksDue::tasks()->where('due_on', '<', $today)->count();
            $stats[] = Tile::make(__('app.engineer_stats.overdue_tasks'), $overdue, $overdue > 0 ? 'danger' : 'success', TaskResource::getUrl('index'));
            $stats[] = Tile::make(__('app.engineer_stats.tasks_this_week'), TasksDue::tasks()->where('due_on', '>=', $today)->count(), 'warning', TaskResource::getUrl('index'));
        }
        if (HealthCaseResource::canViewAny()) {
            $cases = NewCases::cases()->count();
            $stats[] = Tile::make(__('app.engineer_stats.new_cases'), $cases, $cases > 0 ? 'danger' : 'success', HealthCaseResource::getUrl('index'));
        }
        $stats[] = Tile::make(__('app.home.farms'), FarmResource::getEloquentQuery()->count(), 'primary', FarmResource::canViewAny() ? FarmResource::getUrl('index') : null);

        return $stats;
    }
}

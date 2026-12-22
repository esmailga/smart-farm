<?php

namespace App\Filament\Engineer\Pages;

use App\Filament\Engineer\Widgets\NewCases;
use App\Filament\Engineer\Widgets\PlansToApprove;
use App\Filament\Engineer\Widgets\TasksDue;
use App\Filament\Engineer\Widgets\WorkSummary;
use Filament\Pages\Dashboard;

/** The engineer's day in one organization: tasks due, plans to approve and new health cases. */
class EngineerDashboard extends Dashboard
{
    public function getTitle(): string
    {
        return __('app.engineer_dashboard', ['organization' => (string) filament()->getTenant()?->getAttribute('name')]);
    }

    public static function getNavigationLabel(): string
    {
        return __('app.engineer_dashboard_nav');
    }

    public function getWidgets(): array
    {
        return [WorkSummary::class, TasksDue::class, PlansToApprove::class, NewCases::class];
    }

    public function getColumns(): int|array
    {
        return 1;
    }
}

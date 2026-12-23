<?php

namespace App\Filament\Org\Pages;

use App\Filament\Engineer\Widgets\NewCases;
use App\Filament\Engineer\Widgets\TasksDue;
use App\Filament\Org\Resources\HealthCaseResource;
use App\Filament\Org\Resources\TaskResource;
use App\Filament\Org\Widgets\FarmFigures;
use App\Filament\Org\Widgets\FarmSummary;
use Filament\Pages\Dashboard;

/** What needs attention across the organization's farms, and the farms in figures, limited to what this person may see. */
class OrgDashboard extends Dashboard
{
    public function getHeading(): string
    {
        return __('app.home.welcome', ['name' => (string) auth()->user()?->name]);
    }

    public function getWidgets(): array
    {
        return [
            FarmSummary::class,
            FarmFigures::class,
            ...(TaskResource::manageableFarms() !== [] ? [TasksDue::class] : []),
            ...(HealthCaseResource::canViewAny() ? [NewCases::class] : []),
        ];
    }

    public function getColumns(): int|array
    {
        return 1;
    }
}

<?php

namespace App\Filament\Doctor\Pages;

use App\Filament\Doctor\Widgets\MyCases;
use App\Filament\Doctor\Widgets\WorkSummary;
use Filament\Pages\Dashboard;

/** The doctor's day in one organization: cases waiting, own cases and follow-ups. */
class DoctorDashboard extends Dashboard
{
    public function getTitle(): string
    {
        return __('app.doctor_dashboard', ['organization' => (string) filament()->getTenant()?->getAttribute('name')]);
    }

    public static function getNavigationLabel(): string
    {
        return __('app.doctor_dashboard_nav');
    }

    public function getWidgets(): array
    {
        return [WorkSummary::class, MyCases::class];
    }

    public function getColumns(): int|array
    {
        return 1;
    }
}

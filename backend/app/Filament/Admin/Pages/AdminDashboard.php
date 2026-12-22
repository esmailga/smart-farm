<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Widgets\PlatformSummary;
use Filament\Pages\Dashboard;

/** What is waiting for the platform's administrators. */
class AdminDashboard extends Dashboard
{
    public function getHeading(): string
    {
        return __('app.home.welcome', ['name' => (string) auth()->user()?->name]);
    }

    public function getWidgets(): array
    {
        return [PlatformSummary::class];
    }

    public function getColumns(): int|array
    {
        return 1;
    }
}

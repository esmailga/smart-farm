<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Widgets\AddonsChart;
use App\Filament\Admin\Widgets\CustomerSummary;
use App\Filament\Admin\Widgets\MoneySummary;
use App\Filament\Admin\Widgets\NewCustomersChart;
use App\Filament\Admin\Widgets\PackagesChart;
use App\Filament\Admin\Widgets\PlatformSummary;
use App\Filament\Admin\Widgets\QuietOrganizations;
use App\Filament\Admin\Widgets\ReceivedChart;
use App\Filament\Admin\Widgets\SubscriptionSummary;
use Filament\Pages\Dashboard;

/** What is waiting for the platform's administrators, then money, subscriptions and customers. */
class AdminDashboard extends Dashboard
{
    public function getHeading(): string
    {
        return __('app.home.welcome', ['name' => (string) auth()->user()?->name]);
    }

    public function getWidgets(): array
    {
        return [
            PlatformSummary::class,
            MoneySummary::class,
            ReceivedChart::class,
            SubscriptionSummary::class,
            PackagesChart::class,
            AddonsChart::class,
            CustomerSummary::class,
            NewCustomersChart::class,
            QuietOrganizations::class,
        ];
    }

    public function getColumns(): int|array
    {
        return ['default' => 1, 'lg' => 2];
    }
}

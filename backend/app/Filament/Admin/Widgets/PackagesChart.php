<?php

namespace App\Filament\Admin\Widgets;

use App\Domains\Billing\Services\PlatformAnalytics;
use App\Support\Filament\AreaColors;

/** Paid farms on each package. */
class PackagesChart extends PlatformChart
{
    protected bool $sideways = true;

    public function getHeading(): ?string
    {
        return __('app.home.by_package');
    }

    public function getDescription(): ?string
    {
        return __('app.home.by_package_note');
    }

    protected function values(): array
    {
        return array_column(app(PlatformAnalytics::class)->packages(), 'farms', 'name');
    }

    protected function unit(): string
    {
        return __('app.home.farms');
    }

    protected function hex(): string
    {
        return AreaColors::COLORS['farms'];
    }
}

<?php

namespace App\Filament\Admin\Widgets;

use App\Domains\Billing\Services\PlatformAnalytics;
use App\Support\Filament\AreaColors;

/** Organizations registered in each of the last 12 months. */
class NewCustomersChart extends PlatformChart
{
    protected int|string|array $columnSpan = 'full';

    public function getHeading(): ?string
    {
        return __('app.home.new_customers');
    }

    public function getDescription(): ?string
    {
        return __('app.home.new_customers_note');
    }

    protected function values(): array
    {
        return self::named(app(PlatformAnalytics::class)->newOrganizations());
    }

    protected function unit(): string
    {
        return __('app.home.organizations');
    }

    protected function hex(): string
    {
        return AreaColors::COLORS['people'];
    }
}

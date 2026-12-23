<?php

namespace App\Filament\Admin\Widgets;

use App\Domains\Billing\Services\PlatformAnalytics;
use App\Support\Filament\AreaColors;

/** Paid farms with each add-on. */
class AddonsChart extends PlatformChart
{
    protected bool $sideways = true;

    public function getHeading(): ?string
    {
        return __('app.home.by_addon');
    }

    public function getDescription(): ?string
    {
        return __('app.home.by_addon_note');
    }

    protected function values(): array
    {
        return array_column(app(PlatformAnalytics::class)->addons(), 'farms', 'name');
    }

    protected function unit(): string
    {
        return __('app.home.farms');
    }

    protected function hex(): string
    {
        return AreaColors::COLORS['analytics'];
    }
}

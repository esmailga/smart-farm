<?php

namespace App\Filament\Admin\Widgets;

use App\Domains\Billing\Services\PlatformAnalytics;
use App\Support\Filament\AreaColors;

/** Payments approved in each of the last 12 months. */
class ReceivedChart extends PlatformChart
{
    protected int|string|array $columnSpan = 'full';

    public function getHeading(): ?string
    {
        return __('app.home.received_chart');
    }

    public function getDescription(): ?string
    {
        return __('app.home.received_chart_note');
    }

    protected function values(): array
    {
        return self::named(app(PlatformAnalytics::class)->received());
    }

    protected function unit(): string
    {
        return __('billing.currency');
    }

    protected function hex(): string
    {
        return AreaColors::COLORS['money'];
    }
}

<?php

namespace App\Filament\Admin\Widgets;

use App\Domains\Billing\Services\PlatformAnalytics;
use App\Support\Filament\Tile;
use Filament\Widgets\StatsOverviewWidget;

/** Farms by where they stand with billing, and how many trials led to a paid plan. */
class SubscriptionSummary extends StatsOverviewWidget
{
    protected static bool $isLazy = false;

    protected static bool $isDiscovered = false;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    protected function getHeading(): ?string
    {
        return __('app.home.farm_plans');
    }

    protected function getColumns(): int|array
    {
        return ['@sm' => 2, '@xl' => 3];
    }

    protected function getStats(): array
    {
        $figures = app(PlatformAnalytics::class);
        $states = $figures->farmStates();
        $trials = $figures->trials();

        return [
            Tile::make(__('app.home.paid'), number_format($states['active']), 'success'),
            Tile::make(__('app.home.trial'), number_format($states['trial']), 'primary'),
            Tile::make(__('app.home.grace'), number_format($states['grace']), $states['grace'] > 0 ? 'warning' : 'success'),
            Tile::make(__('app.home.read_only'), number_format($states['expired']), $states['expired'] > 0 ? 'danger' : 'success'),
            Tile::make(__('app.home.no_plan'), number_format($states['none'] + $states['pending']), 'gray')
                ->description(__('app.home.pending_plan', ['count' => number_format($states['pending'])])),
            Tile::make(__('app.home.trials_paid'), __('app.home.of', ['count' => number_format($trials['paid']), 'all' => number_format($trials['ended'])]), 'primary')
                ->description($trials['ended'] > 0 ? __('app.home.trials_share', ['percent' => number_format($trials['paid'] / $trials['ended'] * 100)]) : __('app.home.no_trials')),
        ];
    }
}

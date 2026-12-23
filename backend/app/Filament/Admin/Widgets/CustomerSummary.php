<?php

namespace App\Filament\Admin\Widgets;

use App\Domains\Billing\Services\PlatformAnalytics;
use App\Support\Filament\Tile;
use Filament\Widgets\StatsOverviewWidget;

/** How large the platform is: farms, land, plants, people and photos kept for them. */
class CustomerSummary extends StatsOverviewWidget
{
    protected static bool $isLazy = false;

    protected static bool $isDiscovered = false;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    protected function getHeading(): ?string
    {
        return __('app.home.customers');
    }

    protected function getColumns(): int|array
    {
        return ['@sm' => 2, '@xl' => 3];
    }

    protected function getStats(): array
    {
        $customers = app(PlatformAnalytics::class)->customers();
        $megabytes = $customers['photo_bytes'] / 1024 / 1024;

        return [
            Tile::make(__('app.home.organizations'), number_format($customers['organizations']), 'primary'),
            Tile::make(__('app.home.farms'), number_format($customers['farms']), 'success'),
            Tile::make(__('app.home.hectares'), number_format($customers['hectares'], $customers['hectares'] < 100 ? 1 : 0), 'success'),
            Tile::make(__('app.home.plants'), number_format($customers['plants']), 'success'),
            Tile::make(__('app.home.users'), number_format($customers['users']), 'primary')->description(__('app.home.users_note')),
            Tile::make(__('app.home.photos'), __('app.home.megabytes', ['size' => number_format($megabytes, $megabytes > 0 && $megabytes < 100 ? 1 : 0)]), 'gray'),
        ];
    }
}

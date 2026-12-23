<?php

namespace App\Filament\Admin\Widgets;

use App\Domains\Billing\Enums\InvoiceStatus;
use App\Domains\Billing\Services\PlatformAnalytics;
use App\Filament\Admin\Resources\InvoiceResource;
use App\Filament\Admin\Resources\PaymentSubmissionResource;
use App\Filament\Admin\Resources\SubscriptionResource;
use App\Support\Filament\Tile;
use App\Support\Money;
use Filament\Widgets\StatsOverviewWidget;

/** Money received from customers, still owed, and coming up. */
class MoneySummary extends StatsOverviewWidget
{
    protected static bool $isLazy = false;

    protected static bool $isDiscovered = false;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    protected function getHeading(): ?string
    {
        return __('app.home.money');
    }

    protected function getStats(): array
    {
        $figures = app(PlatformAnalytics::class);
        $received = array_values($figures->received());
        [$before, $now] = array_slice($received, -2);
        [$owed, $waiting, $renewals] = [$figures->owed(), $figures->waiting(), $figures->renewals()];

        return [
            Tile::make(__('app.home.received'), Money::format($now, false), 'success', PaymentSubmissionResource::getUrl('index'))
                ->description(__('app.home.received_before', ['amount' => Money::format($before, false)])),
            Tile::make(__('app.home.owed'), Money::format($owed['amount'], false), $owed['count'] > 0 ? 'warning' : 'success', InvoiceResource::getUrl('index', ['filters' => ['status' => ['value' => InvoiceStatus::Unpaid->value]]]))
                ->description(__('app.home.open_invoices', ['count' => number_format($owed['count'])])),
            Tile::make(__('app.home.waiting'), Money::format($waiting['amount'], false), $waiting['count'] > 0 ? 'danger' : 'success', PaymentSubmissionResource::getUrl('index'))
                ->description(__('app.home.waiting_payments', ['count' => number_format($waiting['count'])])),
            Tile::make(__('app.home.renewals', ['days' => PlatformAnalytics::RENEWAL_DAYS]), Money::format($renewals['amount'], false), 'primary', SubscriptionResource::getUrl('index'))
                ->description(__('app.home.renewals_note', ['count' => number_format($renewals['count'])])),
        ];
    }
}

<?php

namespace App\Filament\Admin\Widgets;

use App\Domains\Billing\Enums\SubscriptionStatus;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Admin\Resources\OnSiteVisitRequestResource;
use App\Filament\Admin\Resources\OrganizationResource;
use App\Filament\Admin\Resources\PaymentSubmissionResource;
use App\Filament\Admin\Resources\ProfessionalRequestResource;
use App\Filament\Admin\Resources\SubscriptionResource;
use App\Support\Filament\Tile;
use Filament\Widgets\StatsOverviewWidget;

/** Counts on the platform panel's first page; each opens its list. */
class PlatformSummary extends StatsOverviewWidget
{
    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    protected function getStats(): array
    {
        $payments = (int) PaymentSubmissionResource::getNavigationBadge();
        $requests = (int) ProfessionalRequestResource::getNavigationBadge();
        $visits = (int) OnSiteVisitRequestResource::getNavigationBadge();
        $subscriptions = Subscription::query()->withoutGlobalScopes()->where('status', SubscriptionStatus::Pending->value)->count();

        return [
            Tile::make(__('app.home.payments'), $payments, $payments > 0 ? 'danger' : 'success', PaymentSubmissionResource::getUrl('index')),
            Tile::make(__('app.home.subscriptions'), $subscriptions, $subscriptions > 0 ? 'warning' : 'success', SubscriptionResource::getUrl('index')),
            Tile::make(__('app.home.requests'), $requests, $requests > 0 ? 'warning' : 'success', ProfessionalRequestResource::getUrl('index')),
            Tile::make(__('app.home.on_site_visits'), $visits, $visits > 0 ? 'warning' : 'success', OnSiteVisitRequestResource::getUrl('index')),
            Tile::make(__('app.home.organizations'), Organization::query()->count(), 'primary', OrganizationResource::getUrl('index')),
        ];
    }
}

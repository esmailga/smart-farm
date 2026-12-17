<?php

namespace App\Domains\Billing\Notifications;

use App\Domains\Billing\Enums\SubscriptionStatus;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Farms\Models\Farm;
use App\Models\User;

/** Owners: the subscription ended (grace period started) or the farm became read-only. */
class SubscriptionLapsed extends BillingNotification
{
    public function __construct(public readonly string $subscriptionId) {}

    protected function content(User $notifiable): array
    {
        $subscription = Subscription::query()->withoutGlobalScopes()->findOrFail($this->subscriptionId);
        $farm = Farm::query()->withoutGlobalScopes()->withTrashed()->find($subscription->farm_id);
        $grace = $subscription->status === SubscriptionStatus::Grace;

        return [
            'status' => $grace ? 'warning' : 'danger',
            'title' => __($grace ? 'billing.notify.grace_started' : 'billing.notify.read_only', ['farm' => $farm?->name]),
            'body' => $grace
                ? __('billing.notify.grace_until', ['date' => $subscription->grace_ends_at?->translatedFormat('j F Y')])
                : __('billing.notify.read_only_body'),
            'url' => BillingLinks::billing($subscription->organization_id),
            'action' => null,
        ];
    }
}

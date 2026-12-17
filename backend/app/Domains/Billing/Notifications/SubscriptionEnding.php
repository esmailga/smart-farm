<?php

namespace App\Domains\Billing\Notifications;

use App\Domains\Billing\Enums\SubscriptionStatus;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Farms\Models\Farm;
use App\Models\User;

/** Owners: the subscription or trial ends in a few days. */
class SubscriptionEnding extends BillingNotification
{
    public function __construct(public readonly string $subscriptionId, public readonly int $days) {}

    protected function content(User $notifiable): array
    {
        $subscription = Subscription::query()->withoutGlobalScopes()->findOrFail($this->subscriptionId);
        $farm = Farm::query()->withoutGlobalScopes()->withTrashed()->find($subscription->farm_id);
        $trial = $subscription->status === SubscriptionStatus::Trial;
        $end = $trial ? $subscription->trial_ends_at : $subscription->ends_at;

        return [
            'status' => 'warning',
            'title' => trans_choice($trial ? 'billing.notify.trial_ending' : 'billing.notify.subscription_ending', $this->days, ['farm' => $farm?->name, 'days' => $this->days]),
            'body' => __('billing.notify.ends_on', ['date' => $end?->translatedFormat('j F Y')]).' '.__('billing.notify.renew_hint'),
            'url' => BillingLinks::billing($subscription->organization_id),
            'action' => null,
        ];
    }
}

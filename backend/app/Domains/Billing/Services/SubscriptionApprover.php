<?php

namespace App\Domains\Billing\Services;

use App\Domains\Billing\Enums\BillingCycle;
use App\Domains\Billing\Enums\SubscriptionStatus;
use App\Domains\Billing\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Manual payment flow: a platform admin confirms the payment and activates the
 * subscription. The approval is recorded on the subscription and in the activity log.
 */
class SubscriptionApprover
{
    public function __construct(private readonly Entitlements $entitlements) {}

    public function approve(Subscription $subscription, User $admin): Subscription
    {
        if (! $admin->is_platform_admin) {
            throw new LogicException('Only platform administrators can approve subscriptions.');
        }

        if ($subscription->status !== SubscriptionStatus::Pending) {
            throw new LogicException('Only pending subscriptions can be approved.');
        }

        return DB::transaction(function () use ($subscription, $admin): Subscription {
            // Whole seconds: the column has no fractional seconds and rounding up would
            // put the start a moment in the future.
            $startsAt = $subscription->starts_at ?? now()->startOfSecond();
            $endsAt = $subscription->ends_at ?? ($subscription->billing_cycle === BillingCycle::Yearly
                ? $startsAt->copy()->addYear()
                : $startsAt->copy()->addMonth());

            $subscription->forceFill([
                'status' => SubscriptionStatus::Active,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'approved_by_id' => $admin->getKey(),
                'approved_at' => now(),
            ])->save();

            activity('billing')
                ->performedOn($subscription)
                ->causedBy($admin)
                ->event('approved')
                ->log('subscription_approved');

            $this->entitlements->flush();

            return $subscription;
        });
    }
}

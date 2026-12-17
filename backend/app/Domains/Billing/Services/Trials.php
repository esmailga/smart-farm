<?php

namespace App\Domains\Billing\Services;

use App\Domains\Billing\Enums\SubscriptionStatus;
use App\Domains\Billing\Models\Addon;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Farms\Models\Farm;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Free trials. Every farm gets one, with the trial package and every add-on, for
 * the number of days the platform admin set. Only a platform admin can start
 * another one for the same farm.
 */
class Trials
{
    public function __construct(
        private readonly BillingSettings $settings,
        private readonly SubscriptionBilling $billing,
        private readonly Entitlements $entitlements,
    ) {}

    public function canStart(Farm $farm): bool
    {
        return $farm->trial_used_at === null && $this->billing->paidSubscription($farm) === null;
    }

    /**
     * Starts the farm's trial. $admin is required to start another trial for a farm
     * that already had one; $days overrides the default length.
     */
    public function start(Farm $farm, ?User $admin = null, ?int $days = null): Subscription
    {
        if ($admin !== null) {
            $this->billing->assertAdmin($admin);
        }
        if ($farm->trial_used_at !== null && $admin === null) {
            throw ValidationException::withMessages(['farm_id' => __('messages.billing_trial_used')]);
        }
        if ($this->billing->paidSubscription($farm) !== null) {
            throw ValidationException::withMessages(['farm_id' => __('messages.billing_trial_paid')]);
        }
        $package = $this->settings->trialPackage()
            ?? throw ValidationException::withMessages(['farm_id' => __('messages.billing_package_unavailable')]);
        $days ??= $this->settings->trialDays();
        if ($days < 1) {
            throw ValidationException::withMessages(['days' => __('validation.min.numeric', ['attribute' => __('fields.trial_days'), 'min' => 1])]);
        }

        return DB::transaction(function () use ($farm, $admin, $package, $days): Subscription {
            $now = now()->startOfSecond();
            // An earlier trial still running is replaced by the new one.
            Subscription::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('farm_id', $farm->id)
                ->where('status', SubscriptionStatus::Trial->value)
                ->update(['status' => SubscriptionStatus::Cancelled->value, 'updated_at' => $now]);

            $subscription = Subscription::query()->create([
                'organization_id' => $farm->organization_id,
                'farm_id' => $farm->id,
                'package_id' => $package->id,
                'status' => SubscriptionStatus::Trial,
                'starts_at' => $now,
                'trial_ends_at' => $now->copy()->addDays($days),
                'ends_at' => $now->copy()->addDays($days),
                'notes' => $admin ? __('billing.trial_by_admin', ['name' => $admin->name]) : null,
            ]);
            $this->billing->syncAddons($subscription, Addon::query()->where('is_active', true)->pluck('id')->all(), null);
            $farm->forceFill(['trial_used_at' => $now])->saveQuietly();

            activity('billing')->performedOn($subscription)->causedBy($admin ?? auth()->user())->event('trial_started')
                ->withProperties(['days' => $days, 'farm_id' => $farm->id])->log('trial_started');
            $this->entitlements->flush();

            return $subscription;
        });
    }
}

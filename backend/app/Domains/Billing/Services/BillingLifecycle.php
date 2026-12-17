<?php

namespace App\Domains\Billing\Services;

use App\Domains\Billing\Enums\SubscriptionStatus;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Billing\Notifications\SubscriptionEnding;
use App\Domains\Billing\Notifications\SubscriptionLapsed;
use App\Domains\Farms\Models\Farm;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Runs every hour: reminders before the end date, the grace period after it, then
 * read-only. Also gives farms that never had a subscription their free trial.
 */
class BillingLifecycle
{
    public function __construct(
        private readonly BillingSettings $settings,
        private readonly Payments $payments,
        private readonly Trials $trials,
        private readonly Entitlements $entitlements,
        private readonly FarmBillingStatus $status,
    ) {}

    /** @return array{trials: int, reminders: int, grace: int, expired: int} */
    public function run(): array
    {
        $result = ['trials' => $this->startTrials(), 'reminders' => 0, 'grace' => 0, 'expired' => 0];
        $now = now();
        $graceDays = $this->settings->graceDays();

        // Ended: into the grace period (or straight to expired when there is none).
        $ended = Subscription::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('status', SubscriptionStatus::Active->value)->whereNotNull('ends_at')->where('ends_at', '<=', $now))
                ->orWhere(fn ($q) => $q->where('status', SubscriptionStatus::Trial->value)->whereNotNull('trial_ends_at')->where('trial_ends_at', '<=', $now)))
            ->get();
        foreach ($ended as $subscription) {
            $end = $subscription->status === SubscriptionStatus::Trial ? $subscription->trial_ends_at : $subscription->ends_at;
            $graceEnds = $end->copy()->addDays($graceDays);
            if ($graceDays > 0 && $graceEnds->isFuture()) {
                $subscription->forceFill(['status' => SubscriptionStatus::Grace, 'grace_ends_at' => $graceEnds])->save();
                $result['grace']++;
            } else {
                $subscription->forceFill(['status' => SubscriptionStatus::Expired, 'grace_ends_at' => $graceDays > 0 ? $graceEnds : null])->save();
                $result['expired']++;
            }
            $this->payments->notifyOwners($subscription->organization_id, new SubscriptionLapsed($subscription->id));
        }

        $lapsed = Subscription::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->where('status', SubscriptionStatus::Grace->value)
            ->where(fn ($q) => $q->whereNull('grace_ends_at')->orWhere('grace_ends_at', '<=', $now))->get();
        foreach ($lapsed as $subscription) {
            $subscription->forceFill(['status' => SubscriptionStatus::Expired])->save();
            $result['expired']++;
            $this->payments->notifyOwners($subscription->organization_id, new SubscriptionLapsed($subscription->id));
        }

        $result['reminders'] = $this->remind($now);
        $this->entitlements->flush();
        $this->status->flush();

        return $result;
    }

    /** One reminder per threshold (14, 7, 1 days...) for each end date. */
    private function remind(Carbon $now): int
    {
        $thresholds = $this->settings->reminderDays();
        if ($thresholds === []) {
            return 0;
        }
        $horizon = $now->copy()->addDays($thresholds[0]);
        $sent = 0;

        $due = Subscription::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('status', SubscriptionStatus::Active->value)->whereBetween('ends_at', [$now, $horizon]))
                ->orWhere(fn ($q) => $q->where('status', SubscriptionStatus::Trial->value)->whereBetween('trial_ends_at', [$now, $horizon])))
            ->get();

        foreach ($due as $subscription) {
            $end = $subscription->status === SubscriptionStatus::Trial ? $subscription->trial_ends_at : $subscription->ends_at;
            $daysLeft = (int) ceil($now->diffInDays($end));
            $key = $end->toDateString();
            $log = $subscription->reminders_sent ?? [];
            $already = $log[$key] ?? [];
            $reached = array_values(array_filter($thresholds, fn (int $d) => $daysLeft <= $d && ! in_array($d, $already, true)));
            if ($reached === []) {
                continue;
            }
            // Only the nearest reminder goes out, even if the job missed earlier ones.
            $log[$key] = array_values(array_unique([...$already, ...$reached]));
            $subscription->forceFill(['reminders_sent' => $log])->save();
            $this->payments->notifyOwners($subscription->organization_id, new SubscriptionEnding($subscription->id, max(1, $daysLeft)));
            $sent++;
        }

        return $sent;
    }

    /** Farms that never had a subscription get their one free trial. */
    private function startTrials(): int
    {
        $started = 0;
        $farms = Farm::query()->withoutGlobalScopes()->whereNull('deleted_at')->whereNull('trial_used_at')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('subscriptions')->whereColumn('subscriptions.farm_id', 'farms.id'))
            ->get();
        foreach ($farms as $farm) {
            try {
                $this->trials->start($farm);
                $started++;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $started;
    }
}

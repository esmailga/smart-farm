<?php

namespace App\Domains\Billing\Services;

use App\Domains\Billing\Enums\SubscriptionStatus;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Farms\Models\Farm;
use Illuminate\Support\Carbon;

/**
 * Where a farm stands with billing, and whether it is read-only.
 *
 * A farm becomes read-only once a subscription has started for it (a trial counts)
 * and none is in force any more: everything can still be viewed, reported on and exported,
 * but nothing can be added or changed until it is renewed. Data is never deleted.
 */
class FarmBillingStatus
{
    /** @var array<string, array{state: string, ends_at: Carbon|null, read_only: bool, package: string|null}> */
    private array $cache = [];

    public function isReadOnly(Farm|string $farm): bool
    {
        return $this->of($farm)['read_only'];
    }

    /** @return array{state: string, ends_at: Carbon|null, read_only: bool, package: string|null} */
    public function of(Farm|string $farm): array
    {
        $id = $farm instanceof Farm ? $farm->getKey() : $farm;

        return $this->cache[$id] ??= $this->compute($id);
    }

    public function flush(): void
    {
        $this->cache = [];
    }

    /** @return array{state: string, ends_at: Carbon|null, read_only: bool, package: string|null} */
    private function compute(string $farmId): array
    {
        $base = Subscription::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('farm_id', $farmId);
        $current = (clone $base)->current()->with('package')->latest('starts_at')->first();

        if ($current) {
            $endsAt = match ($current->status) {
                SubscriptionStatus::Trial => $current->trial_ends_at,
                SubscriptionStatus::Grace => $current->grace_ends_at,
                default => $current->ends_at,
            };

            return ['state' => $current->status->value, 'ends_at' => $endsAt, 'read_only' => false, 'package' => $current->package?->name];
        }

        // Only a subscription that once started counts: an order waiting for its first
        // payment does not lock a farm that never had a plan.
        $last = (clone $base)->whereNotNull('starts_at')->latest('starts_at')->first();
        if ($last === null) {
            $pending = (clone $base)->where('status', SubscriptionStatus::Pending->value)->exists();

            return ['state' => $pending ? 'pending' : 'none', 'ends_at' => null, 'read_only' => false, 'package' => null];
        }

        return [
            'state' => 'expired',
            'ends_at' => $last->grace_ends_at ?? $last->ends_at ?? $last->trial_ends_at,
            'read_only' => true,
            'package' => null,
        ];
    }
}

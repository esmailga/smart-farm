<?php

namespace App\Domains\Billing\Models;

use App\Domains\Billing\Enums\BillingCycle;
use App\Domains\Billing\Enums\SubscriptionStatus;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Models\User;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A farm's subscription to a package (+ optional add-ons). Activated manually by a
 * platform admin after a payment is confirmed.
 *
 * @property string $id
 * @property string $farm_id
 * @property string $package_id
 * @property SubscriptionStatus $status
 * @property BillingCycle $billing_cycle
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property Carbon|null $trial_ends_at
 * @property Carbon|null $grace_ends_at
 */
class Subscription extends Model
{
    use BelongsToOrganization, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = [
        'organization_id', 'farm_id', 'package_id', 'status', 'billing_cycle',
        'starts_at', 'ends_at', 'trial_ends_at', 'grace_ends_at', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'billing_cycle' => BillingCycle::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'trial_ends_at' => 'datetime',
            'grace_ends_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    /** @return BelongsTo<Package, $this> */
    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_id');
    }

    /** @return BelongsToMany<Addon, $this> */
    public function addons(): BelongsToMany
    {
        return $this->belongsToMany(Addon::class, 'subscription_addons')
            ->using(SubscriptionAddon::class)
            ->withPivot(['id', 'starts_at', 'ends_at'])
            ->withTimestamps();
    }

    /**
     * Subscriptions granting access right now.
     *
     * @param  Builder<Subscription>  $query
     */
    public function scopeCurrent(Builder $query, ?\DateTimeInterface $at = null): void
    {
        $at ??= now();

        $query
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $at))
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q->where('status', SubscriptionStatus::Active->value)
                    ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $at)))
                ->orWhere(fn (Builder $q) => $q->where('status', SubscriptionStatus::Trial->value)
                    ->where(fn (Builder $q) => $q->whereNull('trial_ends_at')->orWhere('trial_ends_at', '>', $at)))
                ->orWhere(fn (Builder $q) => $q->where('status', SubscriptionStatus::Grace->value)
                    ->where('grace_ends_at', '>', $at)));
    }
}

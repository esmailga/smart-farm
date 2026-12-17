<?php

namespace App\Domains\Billing\Models;

use App\Domains\Billing\Enums\BillingCycle;
use App\Domains\Billing\Enums\SubscriptionStatus;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Billing\Services\FarmBillingStatus;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Models\User;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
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
 * @property Carbon|null $approved_at
 * @property string|null $scheduled_package_id
 * @property list<string>|null $scheduled_addon_ids
 * @property string|null $scheduled_billing_cycle
 * @property array<string, list<int>>|null $reminders_sent
 */
class Subscription extends Model
{
    use BelongsToOrganization, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = [
        'organization_id', 'farm_id', 'package_id', 'status', 'billing_cycle',
        'starts_at', 'ends_at', 'trial_ends_at', 'grace_ends_at', 'notes',
        'scheduled_package_id', 'scheduled_addon_ids', 'scheduled_billing_cycle', 'reminders_sent',
    ];

    protected static function booted(): void
    {
        // What a farm may use, and whether it is read-only, follow its subscriptions.
        $flush = function (): void {
            app(Entitlements::class)->flush();
            app(FarmBillingStatus::class)->flush();
        };
        static::saved($flush);
        static::deleted($flush);
    }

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
            'scheduled_addon_ids' => 'array',
            'reminders_sent' => 'array',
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

    /** @return HasMany<Invoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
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

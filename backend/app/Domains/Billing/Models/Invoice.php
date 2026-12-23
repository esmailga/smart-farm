<?php

namespace App\Domains\Billing\Models;

use App\Domains\Billing\Enums\BillingCycle;
use App\Domains\Billing\Enums\InvoiceKind;
use App\Domains\Billing\Enums\InvoiceStatus;
use App\Domains\Billing\Enums\PaymentStatus;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Models\User;
use App\Support\Concerns\LogsAllActivity;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A bill for one farm. It also records what the farm gets once it is paid:
 * the package, add-ons and billing cycle, and the period it covers.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $farm_id
 * @property string|null $subscription_id
 * @property string $number
 * @property InvoiceKind $kind
 * @property InvoiceStatus $status
 * @property string $package_id
 * @property list<string>|null $addon_ids
 * @property BillingCycle $billing_cycle
 * @property array{package_id: string, addon_ids: list<string>, billing_cycle: string}|null $scheduled_plan
 * @property Carbon|null $period_starts_at
 * @property Carbon|null $period_ends_at
 * @property string $currency
 * @property string $subtotal
 * @property string $discount
 * @property string $total
 * @property string $amount_paid
 * @property Carbon $issued_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $cancelled_at
 * @property string|null $cancel_reason
 */
class Invoice extends Model
{
    use BelongsToOrganization, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = [
        'organization_id', 'farm_id', 'subscription_id', 'number', 'kind', 'status', 'package_id', 'addon_ids',
        'billing_cycle', 'scheduled_plan', 'period_starts_at', 'period_ends_at', 'currency', 'subtotal', 'discount',
        'total', 'amount_paid', 'issued_at', 'paid_at', 'cancelled_at', 'cancel_reason', 'created_by_id', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'kind' => InvoiceKind::class,
            'status' => InvoiceStatus::class,
            'billing_cycle' => BillingCycle::class,
            'addon_ids' => 'array',
            'scheduled_plan' => 'array',
            'period_starts_at' => 'datetime',
            'period_ends_at' => 'datetime',
            'subtotal' => 'decimal:2',
            'discount' => 'decimal:2',
            'total' => 'decimal:2',
            'amount_paid' => 'decimal:2',
            'issued_at' => 'datetime',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class)->withTrashed();
    }

    /** @return BelongsTo<Subscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class)->withTrashed();
    }

    /** @return BelongsTo<Package, $this> */
    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    /** @return HasMany<InvoiceLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)->orderBy('sort');
    }

    /** @return HasMany<PaymentSubmission, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(PaymentSubmission::class)->latest();
    }

    public function balance(): string
    {
        return (string) BigDecimal::of((string) $this->total)->minus((string) $this->amount_paid)->toScale(2);
    }

    public function isOpen(): bool
    {
        return $this->status === InvoiceStatus::Unpaid;
    }

    /** What is left to pay after the payments still waiting for the platform's check. */
    public function missing(): string
    {
        $waiting = (string) $this->payments()->where('status', PaymentStatus::Pending->value)->sum('amount');
        $missing = BigDecimal::of($this->balance())->minus($waiting ?: '0')->toScale(2);

        return (string) ($missing->isNegative() ? BigDecimal::zero()->toScale(2) : $missing);
    }

    public function hasPendingPayment(): bool
    {
        return $this->payments()->where('status', PaymentStatus::Pending->value)->exists();
    }
}

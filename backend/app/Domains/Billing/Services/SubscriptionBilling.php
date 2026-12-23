<?php

namespace App\Domains\Billing\Services;

use App\Domains\Billing\Enums\BillingCycle;
use App\Domains\Billing\Enums\InvoiceKind;
use App\Domains\Billing\Enums\InvoiceLineType;
use App\Domains\Billing\Enums\InvoiceStatus;
use App\Domains\Billing\Enums\PaymentStatus;
use App\Domains\Billing\Enums\SubscriptionStatus;
use App\Domains\Billing\Models\Addon;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Package;
use App\Domains\Billing\Models\Plan;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Farms\Models\Farm;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Orders, renewals, plan changes and settling invoices. All amounts are in YER.
 *
 * - A farm without a paid subscription (none, a trial, or an expired one) gets a
 *   "new" invoice and a pending subscription, activated when the invoice is paid.
 * - The same plan again, or any plan during the grace period, is a renewal: it
 *   extends the subscription from its end date (from the payment date once expired).
 * - A different plan mid-term charges a share of the price for the days left for an
 *   upgrade or an added add-on. Downgrades, removed add-ons and a new billing cycle
 *   wait for the next renewal.
 */
class SubscriptionBilling
{
    public const CURRENCY = 'YER';

    public function __construct(private readonly Entitlements $entitlements) {}

    /** The paid subscription in force (active or in its grace period). A trial is not paid. */
    public function paidSubscription(Farm $farm): ?Subscription
    {
        return Subscription::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->where('farm_id', $farm->getKey())->whereNull('trial_ends_at')
            ->whereIn('status', [SubscriptionStatus::Active->value, SubscriptionStatus::Grace->value])
            ->current()
            ->latest('starts_at')->first();
    }

    /** The subscription that decides what the farm has now, trial included. */
    public function currentSubscription(Farm $farm): ?Subscription
    {
        return Subscription::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->where('farm_id', $farm->getKey())->current()
            ->with(['package', 'addons'])
            ->latest('starts_at')->first();
    }

    /**
     * The most recent paid subscription, even if it has ended. Used to renew. Trials
     * (which keep their trial end date) are not renewed: the owner chooses a plan.
     */
    public function lastPaidSubscription(Farm $farm): ?Subscription
    {
        return Subscription::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->where('farm_id', $farm->getKey())->whereNull('trial_ends_at')
            ->whereIn('status', [SubscriptionStatus::Active->value, SubscriptionStatus::Grace->value, SubscriptionStatus::Expired->value])
            ->whereNotNull('starts_at')
            ->latest('ends_at')->first();
    }

    public function openInvoice(Farm $farm): ?Invoice
    {
        return Invoice::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->where('farm_id', $farm->getKey())->where('status', InvoiceStatus::Unpaid->value)
            ->latest('issued_at')->first();
    }

    public static function price(Plan $plan, BillingCycle $cycle): BigDecimal
    {
        return BigDecimal::of((string) ($cycle === BillingCycle::Yearly ? $plan->price_yearly : $plan->price_monthly));
    }

    public static function periodEnd(\DateTimeInterface $start, BillingCycle $cycle): Carbon
    {
        $start = Carbon::instance($start);

        return $cycle === BillingCycle::Yearly ? $start->copy()->addYear() : $start->copy()->addMonth();
    }

    /**
     * What choosing this plan would cost now, without saving anything.
     *
     * @param  list<string>  $addonIds
     * @return array{kind: InvoiceKind|null, lines: list<array{type: InvoiceLineType, package_id: string|null, addon_id: string|null, description: array<string, string>, days: int|null, amount: string}>, total: string, package_id: string, addon_ids: list<string>, billing_cycle: BillingCycle, scheduled: array{package_id: string, addon_ids: list<string>, billing_cycle: string}|null, period_starts_at: Carbon|null, period_ends_at: Carbon|null, subscription: Subscription|null}
     */
    public function quote(Farm $farm, Package $package, array $addonIds, BillingCycle $cycle): array
    {
        $addons = $this->addons($addonIds);
        $paid = $this->paidSubscription($farm);

        if ($paid === null) {
            return $this->fullQuote(InvoiceKind::New, $package, $addons, $cycle, null, null);
        }

        $paid->loadMissing('addons');
        $currentAddonIds = $paid->addons->pluck('id')->sort()->values()->all();
        $wantedAddonIds = $addons->pluck('id')->sort()->values()->all();
        $same = $paid->package_id === $package->id && $currentAddonIds === $wantedAddonIds && $paid->billing_cycle === $cycle;

        // Same plan, or any plan once the term has ended: a renewal from the end date.
        if ($same || $paid->status === SubscriptionStatus::Grace || $paid->ends_at === null || $paid->ends_at->isPast()) {
            return $this->fullQuote(InvoiceKind::Renewal, $package, $addons, $cycle, $paid, $paid->ends_at);
        }

        return $this->changeQuote($paid, $package, $addons, $cycle);
    }

    /**
     * The owner chose a plan for a farm. Returns the invoice to pay, or null when the
     * change costs nothing now and was scheduled for the next renewal.
     *
     * @param  list<string>  $addonIds
     */
    public function order(Farm $farm, Package $package, array $addonIds, BillingCycle $cycle, User $by): ?Invoice
    {
        if (! $package->is_active) {
            throw ValidationException::withMessages(['package_id' => __('messages.billing_package_unavailable')]);
        }
        $this->assertNoOpenInvoice($farm);
        $quote = $this->quote($farm, $package, $addonIds, $cycle);

        return DB::transaction(function () use ($farm, $quote, $by): ?Invoice {
            if ($quote['kind'] === null) {
                $subscription = $quote['subscription'];
                $subscription->forceFill([
                    'scheduled_package_id' => $quote['scheduled']['package_id'] ?? null,
                    'scheduled_addon_ids' => $quote['scheduled']['addon_ids'] ?? null,
                    'scheduled_billing_cycle' => $quote['scheduled']['billing_cycle'] ?? null,
                ])->save();
                activity('billing')->performedOn($subscription)->causedBy($by)->event('scheduled')
                    ->withProperties(['scheduled' => $quote['scheduled']])->log('subscription_change_scheduled');

                return null;
            }

            $subscription = $quote['subscription'];
            if ($quote['kind'] === InvoiceKind::New) {
                $subscription = Subscription::query()->create([
                    'organization_id' => $farm->organization_id,
                    'farm_id' => $farm->id,
                    'package_id' => $quote['package_id'],
                    'status' => SubscriptionStatus::Pending,
                    'billing_cycle' => $quote['billing_cycle'],
                ]);
                $this->syncAddons($subscription, $quote['addon_ids'], null);
            }

            return $this->issue($farm, $subscription, $quote, $by);
        });
    }

    /** Next term for the farm's paid subscription (also after it expired). */
    public function renew(Farm $farm, User $by): Invoice
    {
        $this->assertNoOpenInvoice($farm);
        $subscription = $this->lastPaidSubscription($farm)
            ?? throw ValidationException::withMessages(['farm_id' => __('messages.billing_nothing_to_renew')]);
        [$packageId, $addonIds, $cycle] = self::nextPlan($subscription);
        $package = Package::query()->find($packageId)
            ?? throw ValidationException::withMessages(['package_id' => __('messages.billing_package_unavailable')]);

        $start = $subscription->status === SubscriptionStatus::Expired ? null : $subscription->ends_at;
        $quote = $this->fullQuote(InvoiceKind::Renewal, $package, $this->addons($addonIds), $cycle, $subscription, $start);

        return DB::transaction(fn () => $this->issue($farm, $subscription, $quote, $by));
    }

    /** What the subscription's next term costs at today's prices, with any change scheduled for it. */
    public function renewalPrice(Subscription $subscription): BigDecimal
    {
        [$packageId, $addonIds, $cycle] = self::nextPlan($subscription);

        return Package::query()->withTrashed()->whereKey($packageId)->get()->concat(Addon::query()->whereKey($addonIds)->get())
            ->reduce(fn (BigDecimal $sum, Plan $plan) => $sum->plus(self::price($plan, $cycle)), BigDecimal::zero());
    }

    /** @return array{0: string, 1: list<string>, 2: BillingCycle} package, add-ons and cycle of the next term */
    private static function nextPlan(Subscription $subscription): array
    {
        $subscription->loadMissing('addons');

        return [
            $subscription->scheduled_package_id ?? $subscription->package_id,
            $subscription->scheduled_addon_ids ?? $subscription->addons->pluck('id')->all(),
            $subscription->scheduled_billing_cycle ? BillingCycle::from($subscription->scheduled_billing_cycle) : $subscription->billing_cycle,
        ];
    }

    /** Cancels an unpaid invoice. A pending subscription made for it is cancelled too. */
    public function cancel(Invoice $invoice, User $by, ?string $reason = null): void
    {
        if ($invoice->status !== InvoiceStatus::Unpaid) {
            throw ValidationException::withMessages(['invoice' => __('messages.billing_invoice_not_open')]);
        }
        if ($invoice->hasPendingPayment() || BigDecimal::of((string) $invoice->amount_paid)->isPositive()) {
            throw ValidationException::withMessages(['invoice' => __('messages.billing_invoice_has_payments')]);
        }

        DB::transaction(function () use ($invoice, $by, $reason): void {
            $invoice->forceFill(['status' => InvoiceStatus::Cancelled, 'cancelled_at' => now(), 'cancel_reason' => $reason])->save();
            $subscription = $invoice->subscription;
            if ($invoice->kind === InvoiceKind::New && $subscription?->status === SubscriptionStatus::Pending) {
                $subscription->forceFill(['status' => SubscriptionStatus::Cancelled])->save();
            }
            activity('billing')->performedOn($invoice)->causedBy($by)->event('cancelled')->log('invoice_cancelled');
        });
    }

    /** Platform admin: sets the invoice's discount (replacing any earlier one). */
    public function discount(Invoice $invoice, string|int|float $amount, ?string $reason, User $admin): Invoice
    {
        $this->assertAdmin($admin);
        if ($invoice->status !== InvoiceStatus::Unpaid) {
            throw ValidationException::withMessages(['amount' => __('messages.billing_invoice_not_open')]);
        }
        $amount = BigDecimal::of((string) $amount)->toScale(2, RoundingMode::HalfUp);
        if ($amount->isNegative() || $amount->isGreaterThan((string) $invoice->subtotal)) {
            throw ValidationException::withMessages(['amount' => __('messages.billing_discount_too_large')]);
        }

        return DB::transaction(function () use ($invoice, $amount, $reason, $admin): Invoice {
            $invoice->lines()->where('type', InvoiceLineType::Discount->value)->delete();
            if ($amount->isPositive()) {
                $invoice->lines()->create([
                    'type' => InvoiceLineType::Discount,
                    'description' => filled($reason)
                        ? ['ar' => __('billing.line_discount_reason', ['reason' => $reason], 'ar'), 'en' => __('billing.line_discount_reason', ['reason' => $reason], 'en')]
                        : ['ar' => __('billing.line_discount', [], 'ar'), 'en' => __('billing.line_discount', [], 'en')],
                    'amount' => (string) $amount->negated(),
                    'sort' => 999,
                ]);
            }
            $invoice->forceFill([
                'discount' => (string) $amount,
                'total' => (string) BigDecimal::of((string) $invoice->subtotal)->minus($amount),
            ])->save();
            activity('billing')->performedOn($invoice)->causedBy($admin)->event('discounted')
                ->withProperties(['discount' => (string) $amount, 'reason' => $reason])->log('invoice_discounted');

            $this->settleIfCovered($invoice, $admin);

            return $invoice->refresh();
        });
    }

    /** Adds an approved amount to the invoice and settles it once fully paid. */
    public function settleIfCovered(Invoice $invoice, User $admin): bool
    {
        if ($invoice->status !== InvoiceStatus::Unpaid) {
            return false;
        }
        $approved = $invoice->payments()->where('status', PaymentStatus::Approved->value)->get()
            ->reduce(fn (BigDecimal $sum, $p) => $sum->plus((string) ($p->approved_amount ?? $p->amount)), BigDecimal::zero());
        $invoice->forceFill(['amount_paid' => (string) $approved->toScale(2)])->save();

        if ($approved->isLessThan((string) $invoice->total)) {
            return false;
        }

        $this->settle($invoice, $admin);

        return true;
    }

    /** The invoice is paid in full: give the farm what it paid for. */
    public function settle(Invoice $invoice, User $admin): void
    {
        DB::transaction(function () use ($invoice, $admin): void {
            $now = now()->startOfSecond();
            $subscription = Subscription::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($invoice->subscription_id);

            if ($invoice->kind === InvoiceKind::Change) {
                $this->syncAddons($subscription, $invoice->addon_ids ?? [], $now);
                $subscription->forceFill([
                    'package_id' => $invoice->package_id,
                    'scheduled_package_id' => $invoice->scheduled_plan['package_id'] ?? null,
                    'scheduled_addon_ids' => $invoice->scheduled_plan['addon_ids'] ?? null,
                    'scheduled_billing_cycle' => $invoice->scheduled_plan['billing_cycle'] ?? null,
                ])->save();
                $start = $now;
                $end = $subscription->ends_at;
            } else {
                // A renewal continues from the end date while the subscription is still in force
                // (active or in its grace period); otherwise the new term starts today.
                $continues = $invoice->kind === InvoiceKind::Renewal
                    && in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::Grace], true)
                    && $subscription->ends_at !== null;
                $start = $continues ? $subscription->ends_at->copy() : $now;
                $end = self::periodEnd($start, $invoice->billing_cycle);

                $this->syncAddons($subscription, $invoice->addon_ids ?? [], null);
                $subscription->forceFill([
                    'package_id' => $invoice->package_id,
                    'billing_cycle' => $invoice->billing_cycle,
                    'status' => SubscriptionStatus::Active,
                    'starts_at' => $subscription->status === SubscriptionStatus::Pending || ! $continues ? $start : ($subscription->starts_at ?? $start),
                    'ends_at' => $end,
                    'grace_ends_at' => null,
                    'scheduled_package_id' => null,
                    'scheduled_addon_ids' => null,
                    'scheduled_billing_cycle' => null,
                    'reminders_sent' => null,
                    'approved_by_id' => $admin->getKey(),
                    'approved_at' => $now,
                ])->save();

                // A trial (or an old pending order) gives way to the paid subscription.
                Subscription::query()->withoutGlobalScopes()->whereNull('deleted_at')
                    ->where('farm_id', $invoice->farm_id)->whereKeyNot($subscription->getKey())
                    ->whereIn('status', [SubscriptionStatus::Trial->value, SubscriptionStatus::Pending->value])
                    ->update(['status' => SubscriptionStatus::Cancelled->value, 'updated_at' => $now]);
            }

            $invoice->forceFill([
                'status' => InvoiceStatus::Paid,
                'paid_at' => $now,
                'period_starts_at' => $start,
                'period_ends_at' => $end,
            ])->save();

            activity('billing')->performedOn($invoice)->causedBy($admin)->event('paid')->log('invoice_paid');
            $this->entitlements->flush();
        });
    }

    /** @param list<string> $addonIds */
    public function syncAddons(Subscription $subscription, array $addonIds, ?Carbon $startsAt): void
    {
        $existing = $subscription->addons()->pluck('addons.id')->all();
        $remove = array_diff($existing, $addonIds);
        if ($remove !== []) {
            $subscription->addons()->detach($remove);
        }
        foreach (array_diff($addonIds, $existing) as $addonId) {
            $subscription->addons()->attach($addonId, ['id' => (string) Str::uuid7(), 'starts_at' => $startsAt]);
        }
        $subscription->unsetRelation('addons');
    }

    /**
     * @param  Collection<int, Addon>  $addons
     * @return array<string, mixed>
     */
    private function fullQuote(InvoiceKind $kind, Package $package, Collection $addons, BillingCycle $cycle, ?Subscription $subscription, ?Carbon $start): array
    {
        $lines = [$this->line(InvoiceLineType::Package, $package, self::price($package, $cycle), null, $cycle)];
        foreach ($addons as $addon) {
            $lines[] = $this->line(InvoiceLineType::Addon, $addon, self::price($addon, $cycle), null, $cycle);
        }

        return [
            'kind' => $kind,
            'lines' => $lines,
            'total' => $this->sum($lines),
            'package_id' => $package->id,
            'addon_ids' => $addons->pluck('id')->values()->all(),
            'billing_cycle' => $cycle,
            'scheduled' => null,
            'period_starts_at' => $start?->copy(),
            'period_ends_at' => $start ? self::periodEnd($start, $cycle) : null,
            'subscription' => $subscription,
        ];
    }

    /**
     * @param  Collection<int, Addon>  $addons
     * @return array<string, mixed>
     */
    private function changeQuote(Subscription $paid, Package $package, Collection $addons, BillingCycle $cycle): array
    {
        $now = CarbonImmutable::now();
        $termCycle = $paid->billing_cycle;
        $termStart = CarbonImmutable::instance($paid->ends_at)->sub($termCycle === BillingCycle::Yearly ? '1 year' : '1 month');
        $termDays = max(1, (int) ceil($termStart->diffInDays($paid->ends_at)));
        $daysLeft = min($termDays, max(0, (int) ceil($now->diffInDays($paid->ends_at))));

        $current = $paid->package()->first();
        $currentAddonIds = $paid->addons->pluck('id')->all();
        $wantedAddonIds = $addons->pluck('id')->values()->all();
        $added = $addons->whereNotIn('id', $currentAddonIds);
        $removed = array_diff($currentAddonIds, $wantedAddonIds);

        $upgrade = $current === null || self::price($package, $termCycle)->isGreaterThan(self::price($current, $termCycle));
        $lines = [];
        if ($package->id !== $paid->package_id && $upgrade) {
            $difference = self::price($package, $termCycle)->minus($current ? self::price($current, $termCycle) : BigDecimal::zero());
            $lines[] = $this->line(InvoiceLineType::Package, $package, $this->prorate($difference, $daysLeft, $termDays), $daysLeft, $termCycle, upgradeFrom: $current);
        }
        foreach ($added as $addon) {
            $lines[] = $this->line(InvoiceLineType::Addon, $addon, $this->prorate(self::price($addon, $termCycle), $daysLeft, $termDays), $daysLeft, $termCycle);
        }

        $nowPackageId = ($package->id !== $paid->package_id && $upgrade) ? $package->id : $paid->package_id;
        $nowAddonIds = array_values(array_unique([...$currentAddonIds, ...$added->pluck('id')->all()]));
        $needsSchedule = $nowPackageId !== $package->id || $removed !== [] || $cycle !== $termCycle;
        $scheduled = $needsSchedule
            ? ['package_id' => $package->id, 'addon_ids' => $wantedAddonIds, 'billing_cycle' => $cycle->value]
            : null;

        return [
            'kind' => $lines === [] ? null : InvoiceKind::Change,
            'lines' => $lines,
            'total' => $this->sum($lines),
            'package_id' => $nowPackageId,
            'addon_ids' => $nowAddonIds,
            'billing_cycle' => $termCycle,
            'scheduled' => $scheduled,
            'period_starts_at' => Carbon::now()->startOfSecond(),
            'period_ends_at' => $paid->ends_at->copy(),
            'subscription' => $paid,
        ];
    }

    /** @param array<string, mixed> $quote */
    private function issue(Farm $farm, Subscription $subscription, array $quote, User $by): Invoice
    {
        $total = $quote['total'];
        $invoice = Invoice::query()->create([
            'organization_id' => $farm->organization_id,
            'farm_id' => $farm->id,
            'subscription_id' => $subscription->id,
            'number' => $this->nextNumber(),
            'kind' => $quote['kind'],
            'status' => InvoiceStatus::Unpaid,
            'package_id' => $quote['package_id'],
            'addon_ids' => $quote['addon_ids'],
            'billing_cycle' => $quote['billing_cycle'],
            'scheduled_plan' => $quote['scheduled'],
            'period_starts_at' => $quote['period_starts_at'],
            'period_ends_at' => $quote['period_ends_at'],
            'currency' => self::CURRENCY,
            'subtotal' => $total,
            'discount' => '0',
            'total' => $total,
            'amount_paid' => '0',
            'issued_at' => now(),
            'created_by_id' => $by->id,
        ]);
        foreach ($quote['lines'] as $i => $line) {
            $invoice->lines()->create([...$line, 'sort' => $i]);
        }
        activity('billing')->performedOn($invoice)->causedBy($by)->event('issued')->log('invoice_issued');

        return $invoice;
    }

    /** INV-2026-00001: numbered in order within each year, never reused. */
    public function nextNumber(): string
    {
        $year = (int) now()->format('Y');
        $number = DB::selectOne(
            'INSERT INTO invoice_counters (year, last_number) VALUES (?, 1)
             ON CONFLICT (year) DO UPDATE SET last_number = invoice_counters.last_number + 1
             RETURNING last_number',
            [$year],
        )->last_number;

        return sprintf('INV-%d-%05d', $year, $number);
    }

    public function assertNoOpenInvoice(Farm $farm): void
    {
        if ($open = $this->openInvoice($farm)) {
            throw ValidationException::withMessages(['farm_id' => __('messages.billing_open_invoice', ['number' => $open->number])]);
        }
    }

    public function assertAdmin(User $user): void
    {
        if (! $user->is_platform_admin) {
            throw new LogicException('Only platform administrators can do this.');
        }
    }

    /**
     * @param  list<string>  $ids
     * @return Collection<int, Addon>
     */
    private function addons(array $ids): Collection
    {
        $addons = Addon::query()->whereIn('id', array_values(array_unique($ids)))->orderBy('sort')->get();
        if ($addons->count() !== count(array_unique($ids)) || $addons->contains(fn (Addon $a) => ! $a->is_active)) {
            throw ValidationException::withMessages(['addon_ids' => __('messages.billing_addon_unavailable')]);
        }

        return $addons;
    }

    private function prorate(BigDecimal $amount, int $days, int $termDays): BigDecimal
    {
        // Whole rials.
        return $amount->multipliedBy($days)->dividedBy($termDays, 0, RoundingMode::HalfUp)->toScale(2);
    }

    /** @return array{type: InvoiceLineType, package_id: string|null, addon_id: string|null, description: array<string, string>, days: int|null, amount: string} */
    private function line(InvoiceLineType $type, Plan $plan, BigDecimal $amount, ?int $days, BillingCycle $cycle, ?Package $upgradeFrom = null): array
    {
        $description = [];
        foreach (['ar', 'en'] as $locale) {
            $name = $plan->getTranslation('name', $locale, true);
            $description[$locale] = match (true) {
                $upgradeFrom !== null => __('billing.line_upgrade', ['from' => $upgradeFrom->getTranslation('name', $locale, true), 'to' => $name, 'days' => $days], $locale),
                $days !== null => __('billing.line_prorated', ['name' => $name, 'days' => $days], $locale),
                default => __('billing.line_period', ['name' => $name, 'cycle' => __('enums.billing_cycle.'.$cycle->value, [], $locale)], $locale),
            };
        }

        return [
            'type' => $type,
            'package_id' => $plan instanceof Package ? $plan->id : null,
            'addon_id' => $plan instanceof Addon ? $plan->id : null,
            'description' => $description,
            'days' => $days,
            'amount' => (string) $amount->toScale(2, RoundingMode::HalfUp),
        ];
    }

    /** @param list<array{amount: string}> $lines */
    private function sum(array $lines): string
    {
        return (string) array_reduce($lines, fn (BigDecimal $sum, array $line) => $sum->plus($line['amount']), BigDecimal::zero())->toScale(2);
    }
}

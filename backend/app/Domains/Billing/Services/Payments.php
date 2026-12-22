<?php

namespace App\Domains\Billing\Services;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Billing\Enums\InvoiceStatus;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Enums\PaymentStatus;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\PaymentSubmission;
use App\Domains\Billing\Notifications\InvoicePaid;
use App\Domains\Billing\Notifications\PaymentReviewed;
use App\Domains\Billing\Notifications\PaymentSubmitted;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use App\Support\Uploads\ImageUploads;
use App\Support\Uploads\ImageUse;
use App\Support\Uploads\StoredImage;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Manual payments: the owner records a payment made outside the system with a
 * receipt photo, and a platform admin approves or rejects it.
 */
class Payments
{
    /** Receipt photos taken for one invoice in 30 days, and from one person in a day. */
    public const RECEIPTS_PER_INVOICE = 5;

    public const RECEIPTS_PER_DAY = 10;

    public function __construct(
        private readonly SubscriptionBilling $billing,
        private readonly AccessManager $access,
        private readonly ImageUploads $images,
    ) {}

    /**
     * @param  array{amount: string|int|float, method: string|PaymentMethod, reference?: string|null, paid_on: string, notes?: string|null}  $data
     */
    public function submit(Invoice $invoice, array $data, User $by, ?UploadedFile $receipt = null): PaymentSubmission
    {
        if ($invoice->status !== InvoiceStatus::Unpaid) {
            throw ValidationException::withMessages(['amount' => __('messages.billing_invoice_not_open')]);
        }
        $method = $data['method'] instanceof PaymentMethod ? $data['method'] : PaymentMethod::from($data['method']);
        $amount = BigDecimal::of((string) $data['amount'])->toScale(2, RoundingMode::HalfUp);
        if (! $amount->isPositive()) {
            throw ValidationException::withMessages(['amount' => __('validation.gt.numeric', ['attribute' => __('fields.amount'), 'value' => 0])]);
        }
        if ($method !== PaymentMethod::Cash && $receipt === null) {
            throw ValidationException::withMessages(['receipt' => __('messages.billing_receipt_required')]);
        }
        if (now()->startOfDay()->lt(Carbon::parse($data['paid_on'])->startOfDay())) {
            throw ValidationException::withMessages(['paid_on' => __('messages.billing_paid_on_future')]);
        }

        if ($receipt !== null) {
            $this->images->countTowards('invoice:'.$invoice->id, self::RECEIPTS_PER_INVOICE, 30 * 86400, 1, 'receipt', 'messages.receipt_upload_limit');
            $this->images->countTowards('receipts:'.$by->id, self::RECEIPTS_PER_DAY, 86400, 1, 'receipt', 'messages.receipt_upload_limit');
        }

        $payment = DB::transaction(function () use ($invoice, $data, $by, $receipt, $method, $amount): PaymentSubmission {
            // The invoice may have been paid or cancelled since the page was opened.
            $status = Invoice::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($invoice->id)->status;
            if ($status !== InvoiceStatus::Unpaid) {
                throw ValidationException::withMessages(['amount' => __('messages.billing_invoice_not_open')]);
            }
            $payment = PaymentSubmission::query()->create([
                'organization_id' => $invoice->organization_id,
                'invoice_id' => $invoice->id,
                'submitted_by_id' => $by->id,
                'amount' => (string) $amount,
                'currency' => SubscriptionBilling::CURRENCY,
                'method' => $method,
                'reference' => $data['reference'] ?? null,
                'paid_on' => $data['paid_on'],
                'notes' => $data['notes'] ?? null,
                'status' => PaymentStatus::Pending,
            ]);
            if ($receipt) {
                $image = $this->images->storeOne($receipt, "payment-receipts/{$invoice->organization_id}/{$invoice->id}", ImageUse::Receipt, $by, 'receipt');
                $payment->forceFill([
                    'receipt_path' => $image->path, 'receipt_original_hash' => $image->originalHash, 'receipt_hash' => $image->hash,
                    'receipt_duplicate' => $this->receiptUsedBefore($invoice, $image),
                ])->save();
            }

            return $payment;
        });

        Notification::send(User::query()->where('is_platform_admin', true)->where('is_active', true)->get(), new PaymentSubmitted($payment->id));

        return $payment;
    }

    /** Whether the same picture was sent for another invoice, by anyone. */
    private function receiptUsedBefore(Invoice $invoice, StoredImage $image): bool
    {
        $hashes = [$image->originalHash, $image->hash];

        return PaymentSubmission::query()->withoutGlobalScopes()->where('invoice_id', '!=', $invoice->id)
            ->where(fn ($q) => $q->whereIn('receipt_original_hash', $hashes)->orWhereIn('receipt_hash', $hashes))->exists();
    }

    /** Approves a payment; $amount corrects what was actually received. */
    public function approve(PaymentSubmission $payment, User $admin, string|int|float|null $amount = null): PaymentSubmission
    {
        $this->billing->assertAdmin($admin);
        if ($payment->status !== PaymentStatus::Pending) {
            throw ValidationException::withMessages(['payment' => __('messages.billing_payment_reviewed')]);
        }
        $received = BigDecimal::of((string) ($amount ?? $payment->amount))->toScale(2, RoundingMode::HalfUp);
        if ($received->isNegative()) {
            throw ValidationException::withMessages(['approved_amount' => __('validation.min.numeric', ['attribute' => __('fields.approved_amount'), 'min' => 0])]);
        }

        $paid = DB::transaction(function () use ($payment, $admin, $received): bool {
            $payment->forceFill([
                'status' => PaymentStatus::Approved,
                'approved_amount' => (string) $received,
                'reviewed_by_id' => $admin->id,
                'reviewed_at' => now(),
            ])->save();
            activity('billing')->performedOn($payment)->causedBy($admin)->event('approved')->log('payment_approved');

            $invoice = Invoice::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($payment->invoice_id);

            return $this->billing->settleIfCovered($invoice, $admin);
        });

        $this->notifyOwners($payment->organization_id, new PaymentReviewed($payment->id));
        if ($paid) {
            $this->notifyOwners($payment->organization_id, new InvoicePaid($payment->invoice_id));
        }

        return $payment->refresh();
    }

    public function reject(PaymentSubmission $payment, User $admin, string $reason): PaymentSubmission
    {
        $this->billing->assertAdmin($admin);
        if ($payment->status !== PaymentStatus::Pending) {
            throw ValidationException::withMessages(['payment' => __('messages.billing_payment_reviewed')]);
        }
        if (blank($reason)) {
            throw ValidationException::withMessages(['rejection_reason' => __('validation.required', ['attribute' => __('fields.rejection_reason')])]);
        }
        $payment->forceFill([
            'status' => PaymentStatus::Rejected,
            'rejection_reason' => $reason,
            'reviewed_by_id' => $admin->id,
            'reviewed_at' => now(),
        ])->save();
        activity('billing')->performedOn($payment)->causedBy($admin)->event('rejected')->log('payment_rejected');

        $this->notifyOwners($payment->organization_id, new PaymentReviewed($payment->id));

        return $payment;
    }

    /**
     * Platform admin records money received directly (for example cash at the office,
     * or a free invoice) and marks it approved in one step.
     *
     * @param  array{amount: string|int|float, method: string|PaymentMethod, reference?: string|null, paid_on: string, notes?: string|null}  $data
     */
    public function record(Invoice $invoice, array $data, User $admin): PaymentSubmission
    {
        $this->billing->assertAdmin($admin);
        if ($invoice->status !== InvoiceStatus::Unpaid) {
            throw ValidationException::withMessages(['amount' => __('messages.billing_invoice_not_open')]);
        }
        $amount = BigDecimal::of((string) $data['amount'])->toScale(2, RoundingMode::HalfUp);
        if ($amount->isNegative()) {
            throw ValidationException::withMessages(['amount' => __('validation.min.numeric', ['attribute' => __('fields.amount'), 'min' => 0])]);
        }

        $paid = false;
        $payment = DB::transaction(function () use ($invoice, $data, $admin, $amount, &$paid): PaymentSubmission {
            $payment = PaymentSubmission::query()->create([
                'organization_id' => $invoice->organization_id,
                'invoice_id' => $invoice->id,
                'submitted_by_id' => $admin->id,
                'amount' => (string) $amount,
                'currency' => SubscriptionBilling::CURRENCY,
                'method' => $data['method'] instanceof PaymentMethod ? $data['method'] : PaymentMethod::from($data['method']),
                'reference' => $data['reference'] ?? null,
                'paid_on' => $data['paid_on'],
                'notes' => $data['notes'] ?? null,
                'status' => PaymentStatus::Approved,
                'approved_amount' => (string) $amount,
                'reviewed_by_id' => $admin->id,
                'reviewed_at' => now(),
            ]);
            activity('billing')->performedOn($payment)->causedBy($admin)->event('recorded')->log('payment_recorded');
            $paid = $this->billing->settleIfCovered($invoice, $admin);

            return $payment;
        });

        if ($paid) {
            $this->notifyOwners($invoice->organization_id, new InvoicePaid($invoice->id));
        }

        return $payment;
    }

    /** People who manage billing for the organization (owners). @return Collection<int, User> */
    public function billingContacts(string $organizationId): Collection
    {
        $organization = Organization::query()->find($organizationId);
        if (! $organization) {
            return collect();
        }

        return $organization->users()->where('users.is_active', true)->get()
            ->filter(fn (User $user) => $this->access->can($user, $organization, Permission::BillingManage))
            ->values();
    }

    public function notifyOwners(string $organizationId, \Illuminate\Notifications\Notification $notification): void
    {
        Notification::send($this->billingContacts($organizationId), $notification);
    }
}

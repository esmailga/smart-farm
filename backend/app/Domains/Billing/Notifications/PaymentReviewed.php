<?php

namespace App\Domains\Billing\Notifications;

use App\Domains\Billing\Enums\PaymentStatus;
use App\Domains\Billing\Models\PaymentSubmission;
use App\Models\User;
use App\Support\Money;

/** Owners: their payment was approved or rejected. */
class PaymentReviewed extends BillingNotification
{
    public function __construct(public readonly string $paymentId) {}

    protected function content(User $notifiable): array
    {
        $payment = PaymentSubmission::query()->withoutGlobalScopes()->with('invoice')->findOrFail($this->paymentId);
        $approved = $payment->status === PaymentStatus::Approved;

        return [
            'status' => $approved ? 'success' : 'danger',
            'title' => __($approved ? 'billing.notify.payment_approved' : 'billing.notify.payment_rejected', [
                'amount' => Money::format($payment->approved_amount ?? $payment->amount),
                'number' => $payment->invoice?->number,
            ]),
            'body' => $approved ? null : __('billing.notify.reason', ['reason' => $payment->rejection_reason]),
            'url' => BillingLinks::invoices($payment->organization_id),
            'action' => null,
        ];
    }
}

<?php

namespace App\Domains\Billing\Notifications;

use App\Domains\Billing\Models\PaymentSubmission;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Admin\Resources\PaymentSubmissionResource;
use App\Models\User;
use App\Support\Money;

/** Platform admins: an owner recorded a payment to review. */
class PaymentSubmitted extends BillingNotification
{
    public function __construct(public readonly string $paymentId) {}

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['database'];
    }

    protected function content(User $notifiable): array
    {
        $payment = PaymentSubmission::query()->withoutGlobalScopes()->with('invoice')->findOrFail($this->paymentId);
        $organization = Organization::query()->find($payment->organization_id);

        return [
            'status' => $payment->receipt_duplicate ? 'warning' : 'info',
            'title' => __('billing.notify.payment_submitted', ['organization' => $organization?->name, 'number' => $payment->invoice?->number]),
            'body' => Money::format($payment->amount).' · '.$payment->method->getLabel()
                .($payment->receipt_duplicate ? ' · '.__('billing.receipt_duplicate') : ''),
            'url' => PaymentSubmissionResource::getUrl('index', panel: 'admin'),
            'action' => __('billing.review_payments'),
        ];
    }
}

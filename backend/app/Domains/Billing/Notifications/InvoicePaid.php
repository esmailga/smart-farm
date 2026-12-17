<?php

namespace App\Domains\Billing\Notifications;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Farms\Models\Farm;
use App\Models\User;

/** Owners: the invoice is paid and the subscription is active or extended. */
class InvoicePaid extends BillingNotification
{
    public function __construct(public readonly string $invoiceId) {}

    protected function content(User $notifiable): array
    {
        $invoice = Invoice::query()->withoutGlobalScopes()->findOrFail($this->invoiceId);
        $farm = Farm::query()->withoutGlobalScopes()->withTrashed()->find($invoice->farm_id);
        $subscription = $invoice->subscription;

        return [
            'status' => 'success',
            'title' => __('billing.notify.invoice_paid', ['number' => $invoice->number, 'farm' => $farm?->name]),
            'body' => $subscription?->ends_at ? __('billing.notify.active_until', ['date' => $subscription->ends_at->translatedFormat('j F Y')]) : null,
            'url' => BillingLinks::billing($invoice->organization_id),
            'action' => null,
        ];
    }
}

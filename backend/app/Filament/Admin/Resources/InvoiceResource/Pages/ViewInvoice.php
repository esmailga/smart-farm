<?php

namespace App\Filament\Admin\Resources\InvoiceResource\Pages;

use App\Domains\Billing\Enums\InvoiceStatus;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Services\Payments;
use App\Domains\Billing\Services\SubscriptionBilling;
use App\Filament\Admin\Resources\InvoiceResource;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use App\Support\LocalDay;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

/**
 * @property Invoice $record
 */
class ViewInvoice extends ViewRecord
{
    protected static string $resource = InvoiceResource::class;

    public function getTitle(): string
    {
        return __('resources.invoice.singular').' '.$this->record->number;
    }

    protected function getHeaderActions(): array
    {
        $open = fn () => $this->record->status === InvoiceStatus::Unpaid;

        return [
            Action::make('pdf')
                ->label(__('billing.download_pdf'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->url(fn () => route('billing.invoices.pdf', ['invoice' => $this->record, 'lang' => app()->getLocale()]))
                ->openUrlInNewTab(),
            Action::make('discount')
                ->label(__('billing.add_discount'))
                ->icon(Heroicon::OutlinedReceiptPercent)
                ->visible($open)
                ->fillForm(fn () => ['amount' => $this->record->discount])
                ->schema([
                    TextInput::make('amount')->label(__('fields.discount'))->numeric()->minValue(0)->required()
                        ->maxValue(fn () => (float) $this->record->subtotal)->suffix(__('billing.currency')),
                    TextInput::make('reason')->label(__('fields.reason'))->maxLength(255),
                ])
                ->action(function (array $data): void {
                    ViewHealthCase::guard(fn () => app(SubscriptionBilling::class)->discount($this->record, $data['amount'], $data['reason'] ?? null, auth()->user()));
                    Notification::make()->success()->title(__('billing.discount_saved'))->send();
                    $this->redirect(InvoiceResource::getUrl('view', ['record' => $this->record]));
                }),
            Action::make('record')
                ->label(__('billing.mark_paid'))
                ->icon(Heroicon::OutlinedBanknotes)
                ->color('success')
                ->visible($open)
                ->modalDescription(__('billing.mark_paid_help'))
                ->fillForm(fn () => ['amount' => $this->record->balance(), 'method' => PaymentMethod::Cash->value, 'paid_on' => LocalDay::in(auth()->user()?->timezone)->toDateString()])
                ->schema([
                    TextInput::make('amount')->label(__('fields.amount'))->numeric()->minValue(0)->required()->suffix(__('billing.currency')),
                    Select::make('method')->label(__('fields.payment_method'))->options(PaymentMethod::class)->required(),
                    TextInput::make('reference')->label(__('fields.payment_reference'))->maxLength(255),
                    DatePicker::make('paid_on')->label(__('fields.paid_on'))->required(),
                    Textarea::make('notes')->label(__('fields.notes'))->rows(2),
                ])
                ->action(function (array $data): void {
                    ViewHealthCase::guard(fn () => app(Payments::class)->record($this->record, $data, auth()->user()));
                    Notification::make()->success()->title(__('billing.payment_recorded'))->send();
                    $this->redirect(InvoiceResource::getUrl('view', ['record' => $this->record]));
                }),
            Action::make('cancel')
                ->label(__('billing.cancel_invoice'))
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->visible(fn () => $open() && ! $this->record->hasPendingPayment())
                ->schema([TextInput::make('reason')->label(__('fields.reason'))->maxLength(255)])
                ->action(function (array $data): void {
                    ViewHealthCase::guard(fn () => app(SubscriptionBilling::class)->cancel($this->record, auth()->user(), $data['reason'] ?? null));
                    Notification::make()->success()->title(__('billing.invoice_cancelled'))->send();
                    $this->redirect(InvoiceResource::getUrl('view', ['record' => $this->record]));
                }),
        ];
    }
}

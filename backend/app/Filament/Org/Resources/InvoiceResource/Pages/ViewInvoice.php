<?php

namespace App\Filament\Org\Resources\InvoiceResource\Pages;

use App\Domains\Billing\Enums\InvoiceStatus;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Services\Payments;
use App\Domains\Billing\Services\SubscriptionBilling;
use App\Filament\Org\Pages\Billing;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use App\Filament\Org\Resources\InvoiceResource;
use App\Support\Uploads\ImageUse;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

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
        return [
            Action::make('pdf')
                ->label(__('billing.download_pdf'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->url(fn () => route('billing.invoices.pdf', ['invoice' => $this->record, 'lang' => app()->getLocale()]))
                ->openUrlInNewTab(),
            Action::make('pay')
                ->label(__('billing.record_payment'))
                ->icon(Heroicon::OutlinedBanknotes)
                ->color('success')
                ->visible(fn () => $this->record->status === InvoiceStatus::Unpaid && (float) $this->record->missing() > 0)
                ->modalDescription(fn () => __($this->record->hasPendingPayment() ? 'billing.record_missing_help' : 'billing.record_payment_help'))
                ->fillForm(fn () => ['amount' => $this->record->missing(), 'method' => PaymentMethod::BankTransfer->value, 'paid_on' => tenant()->today()->toDateString()])
                ->schema([
                    TextInput::make('amount')->label(__('fields.amount'))->numeric()->minValue(1)->required()->suffix(__('billing.currency')),
                    Select::make('method')->label(__('fields.payment_method'))->options(PaymentMethod::class)->required()->live(),
                    TextInput::make('reference')->label(__('fields.payment_reference'))->maxLength(255)
                        ->helperText(__('billing.reference_help')),
                    DatePicker::make('paid_on')->label(__('fields.paid_on'))->required()->maxDate(fn () => tenant()->today()),
                    ImageUse::Receipt->prepare(FileUpload::make('receipt'))->label(__('fields.receipt'))->maxSize(8192)->storeFiles(false)
                        ->required(fn (Get $get) => $get('method') !== PaymentMethod::Cash->value)
                        ->helperText(__('billing.receipt_help')),
                    Textarea::make('notes')->label(__('fields.notes'))->rows(2),
                ])
                ->action(function (array $data): void {
                    $receipt = $data['receipt'] ?? null;
                    if (is_array($receipt)) {
                        $receipt = reset($receipt) ?: null;
                    }
                    ViewHealthCase::guard(fn () => app(Payments::class)->submit($this->record, [
                        'amount' => $data['amount'], 'method' => $data['method'], 'reference' => $data['reference'] ?? null,
                        'paid_on' => $data['paid_on'], 'notes' => $data['notes'] ?? null,
                    ], auth()->user(), $receipt instanceof TemporaryUploadedFile ? $receipt : null));
                    Notification::make()->success()->title(__('billing.payment_submitted'))->send();
                    $this->redirect(InvoiceResource::getUrl('view', ['record' => $this->record]));
                }),
            Action::make('cancel')
                ->label(__('billing.cancel_invoice'))
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->visible(fn () => $this->record->status === InvoiceStatus::Unpaid && ! $this->record->hasPendingPayment())
                ->requiresConfirmation()
                ->action(function (): void {
                    ViewHealthCase::guard(fn () => app(SubscriptionBilling::class)->cancel($this->record, auth()->user()));
                    Notification::make()->success()->title(__('billing.invoice_cancelled'))->send();
                    $this->redirect(Billing::getUrl());
                }),
        ];
    }
}

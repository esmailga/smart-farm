<?php

namespace App\Filament\Concerns;

use App\Domains\Billing\Enums\InvoiceStatus;
use App\Domains\Billing\Enums\PaymentStatus;
use App\Domains\Billing\Models\Addon;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\InvoiceLine;
use App\Domains\Billing\Models\PaymentSubmission;
use App\Support\Localization\Locales;
use App\Support\Money;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;

/** Invoice screens shared by the organization and admin panels. */
final class InvoiceSchema
{
    /** @return list<TextColumn> */
    public static function columns(bool $withOrganization): array
    {
        return array_values(array_filter([
            TextColumn::make('number')->label(__('fields.invoice_number'))->searchable()->weight('bold'),
            $withOrganization ? TextColumn::make('organization.name')->label(__('resources.organization.singular'))->searchable() : null,
            TextColumn::make('farm.name')->label(__('fields.farm')),
            TextColumn::make('kind')->label(__('fields.invoice_kind'))->badge()->color('gray'),
            TextColumn::make('total')->label(__('billing.total'))->formatStateUsing(fn ($state) => Money::format($state)),
            TextColumn::make('amount_paid')->label(__('fields.amount_paid'))->formatStateUsing(fn ($state) => Money::format($state)),
            TextColumn::make('status')->label(__('fields.status'))->badge()
                ->color(fn (InvoiceStatus $state) => match ($state) {
                    InvoiceStatus::Paid => 'success',
                    InvoiceStatus::Unpaid => 'warning',
                    InvoiceStatus::Cancelled => 'gray',
                }),
            TextColumn::make('issued_at')->label(__('fields.issued_at'))->date()->sortable(),
        ]));
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('resources.invoice.singular'))->columns(['default' => 1, 'md' => 3])->columnSpanFull()->schema([
                TextEntry::make('number')->label(__('fields.invoice_number'))->weight('bold'),
                TextEntry::make('farm.name')->label(__('fields.farm')),
                TextEntry::make('status')->label(__('fields.status'))->badge(),
                TextEntry::make('kind')->label(__('fields.invoice_kind')),
                TextEntry::make('package.name')->label(__('resources.package.singular')),
                TextEntry::make('addons')->label(__('resources.addon.plural'))
                    ->state(fn (Invoice $record) => Addon::withTrashed()->whereIn('id', $record->addon_ids ?? [])->orderBy('sort')->get()->map->name->implode(Locales::listSeparator()) ?: '—'),
                TextEntry::make('billing_cycle')->label(__('fields.billing_cycle')),
                TextEntry::make('period')->label(__('fields.period'))
                    ->state(fn (Invoice $record) => self::period($record)),
                TextEntry::make('issued_at')->label(__('fields.issued_at'))->date(),
            ]),
            Section::make(__('fields.invoice_lines'))->columnSpanFull()->schema([
                RepeatableEntry::make('lines')->label(__('fields.invoice_lines'))->hiddenLabel()->columns(['default' => 1, 'md' => 4])->schema([
                    TextEntry::make('description')->label(__('fields.description'))->hiddenLabel()->columnSpan(['md' => 3])
                        ->state(fn (InvoiceLine $record) => $record->label()),
                    TextEntry::make('amount')->label(__('fields.amount'))->hiddenLabel()->alignEnd()->formatStateUsing(fn ($state) => Money::format($state)),
                ]),
                TextEntry::make('total')->label(__('billing.total'))->weight('bold')->formatStateUsing(fn ($state) => Money::format($state)),
                TextEntry::make('amount_paid')->label(__('fields.amount_paid'))->formatStateUsing(fn ($state) => Money::format($state)),
                TextEntry::make('balance')->label(__('billing.balance'))
                    ->state(fn (Invoice $record) => Money::format($record->status === InvoiceStatus::Cancelled ? 0 : $record->balance())),
            ]),
            Section::make(__('resources.payment.plural'))->columnSpanFull()
                ->visible(fn (Invoice $record) => $record->payments()->exists())
                ->schema([
                    RepeatableEntry::make('payments')->label(__('resources.payment.plural'))->hiddenLabel()->columns(['default' => 1, 'md' => 4])->schema([
                        TextEntry::make('amount')->label(__('fields.amount'))->formatStateUsing(fn ($state) => Money::format($state)),
                        TextEntry::make('method')->label(__('fields.payment_method')),
                        TextEntry::make('reference')->label(__('fields.payment_reference'))->placeholder('—'),
                        TextEntry::make('paid_on')->label(__('fields.paid_on'))->date(),
                        TextEntry::make('status')->label(__('fields.status'))->badge()
                            ->color(fn (PaymentStatus $state) => match ($state) {
                                PaymentStatus::Approved => 'success',
                                PaymentStatus::Pending => 'warning',
                                PaymentStatus::Rejected => 'danger',
                            }),
                        TextEntry::make('approved_amount')->label(__('fields.approved_amount'))->placeholder('—')
                            ->formatStateUsing(fn ($state) => Money::format($state)),
                        TextEntry::make('rejection_reason')->label(__('fields.rejection_reason'))->placeholder('—')
                            ->visible(fn (PaymentSubmission $record) => $record->status === PaymentStatus::Rejected),
                        TextEntry::make('receipt')->label(__('fields.receipt'))
                            ->state(fn (PaymentSubmission $record) => $record->receipt_path ? __('billing.view_receipt') : '—')
                            ->url(fn (PaymentSubmission $record) => $record->receipt_path ? route('billing.payments.receipt', $record) : null, true),
                    ]),
                ]),
        ]);
    }

    public static function period(Invoice $record): string
    {
        if ($record->period_starts_at && $record->period_ends_at) {
            return $record->period_starts_at->translatedFormat('j M Y').' – '.$record->period_ends_at->translatedFormat('j M Y');
        }

        return __('billing.period_on_payment');
    }
}

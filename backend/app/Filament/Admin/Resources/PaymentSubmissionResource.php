<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Enums\PaymentStatus;
use App\Domains\Billing\Models\PaymentSubmission;
use App\Domains\Billing\Services\Payments;
use App\Filament\Admin\Resources\PaymentSubmissionResource\Pages;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** Payments owners recorded, waiting for a platform admin to approve or reject them. */
class PaymentSubmissionResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = PaymentSubmission::class;

    protected static string $translationKey = 'payment';

    protected static ?string $navigationGroupKey = 'billing';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?int $navigationSort = 1;

    public static function getNavigationBadge(): ?string
    {
        $count = PaymentSubmission::query()->where('status', PaymentStatus::Pending->value)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['invoice.farm', 'invoice.organization', 'submittedBy']))
            ->columns([
                TextColumn::make('invoice.organization.name')->label(__('resources.organization.singular'))->searchable()
                    ->description(fn (PaymentSubmission $record) => $record->invoice?->farm?->name),
                TextColumn::make('invoice.number')->label(__('fields.invoice_number'))->searchable()->wrap(false)
                    ->url(fn (PaymentSubmission $record) => InvoiceResource::getUrl('view', ['record' => $record->invoice_id])),
                TextColumn::make('amount')->label(__('fields.amount'))->formatStateUsing(fn ($state) => self::unbroken(Money::format($state)))
                    ->description(fn (PaymentSubmission $record) => __('billing.invoice_total').': '.self::unbroken(Money::format($record->invoice?->total))),
                TextColumn::make('method')->label(__('fields.payment_method'))
                    ->description(fn (PaymentSubmission $record) => $record->reference)->searchable(['reference'])->wrap(false),
                TextColumn::make('paid_on')->label(__('fields.paid_on'))->date(),
                TextColumn::make('receipt')->label(__('fields.receipt'))
                    ->state(fn (PaymentSubmission $record) => $record->receipt_path ? __('billing.view_receipt') : '—')
                    ->url(fn (PaymentSubmission $record) => $record->receipt_path ? route('billing.payments.receipt', $record) : null, true)
                    ->description(fn (PaymentSubmission $record) => $record->receipt_duplicate ? __('billing.receipt_duplicate') : null)
                    ->color(fn (PaymentSubmission $record) => $record->receipt_duplicate ? 'danger' : null),
                TextColumn::make('status')->label(__('fields.status'))->badge()
                    ->color(fn (PaymentStatus $state) => match ($state) {
                        PaymentStatus::Approved => 'success',
                        PaymentStatus::Pending => 'warning',
                        PaymentStatus::Rejected => 'danger',
                    }),
                TextColumn::make('created_at')->label(__('fields.submitted_at'))->dateTime()->sortable()
                    ->description(fn (PaymentSubmission $record) => $record->submittedBy?->name),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('fields.status'))->options(PaymentStatus::class)
                    ->default(PaymentStatus::Pending->value),
                SelectFilter::make('method')->label(__('fields.payment_method'))->options(PaymentMethod::class),
            ])
            ->recordActions([
                Action::make('approve')
                    ->label(__('actions.approve'))
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->visible(fn (PaymentSubmission $record) => $record->status === PaymentStatus::Pending)
                    ->fillForm(fn (PaymentSubmission $record) => ['approved_amount' => $record->amount])
                    ->schema([
                        TextInput::make('approved_amount')->label(__('fields.approved_amount'))->numeric()->minValue(0)->required()
                            ->suffix(__('billing.currency'))->helperText(__('billing.approved_amount_help')),
                    ])
                    ->action(function (PaymentSubmission $record, array $data): void {
                        ViewHealthCase::guard(fn () => app(Payments::class)->approve($record, auth()->user(), $data['approved_amount']));
                        Notification::make()->success()->title(__('billing.payment_approved'))->send();
                    }),
                Action::make('reject')
                    ->label(__('actions.reject'))
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->visible(fn (PaymentSubmission $record) => $record->status === PaymentStatus::Pending)
                    ->schema([
                        Textarea::make('rejection_reason')->label(__('fields.rejection_reason'))->required()->maxLength(1000),
                    ])
                    ->action(function (PaymentSubmission $record, array $data): void {
                        ViewHealthCase::guard(fn () => app(Payments::class)->reject($record, auth()->user(), $data['rejection_reason']));
                        Notification::make()->success()->title(__('billing.payment_rejected'))->send();
                    }),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPaymentSubmissions::route('/'),
        ];
    }

    /** Keeps an amount and its currency on one line. */
    private static function unbroken(string $amount): string
    {
        return str_replace(' ', "\u{00A0}", $amount);
    }
}

<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Billing\Enums\InvoiceKind;
use App\Domains\Billing\Enums\InvoiceStatus;
use App\Domains\Billing\Models\Invoice;
use App\Filament\Admin\Resources\InvoiceResource\Pages;
use App\Filament\Concerns\InvoiceSchema;
use App\Filament\Concerns\TranslatedResource;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** Every organization's invoices: discounts, payments received directly, cancelling. */
class InvoiceResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = Invoice::class;

    protected static string $translationKey = 'invoice';

    protected static ?string $navigationGroupKey = 'billing';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'number';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function infolist(Schema $schema): Schema
    {
        return InvoiceSchema::infolist($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['organization', 'farm']))
            ->columns(InvoiceSchema::columns(withOrganization: true))
            ->filters([
                SelectFilter::make('status')->label(__('fields.status'))->options(InvoiceStatus::class),
                SelectFilter::make('kind')->label(__('fields.invoice_kind'))->options(InvoiceKind::class),
                SelectFilter::make('organization_id')->label(__('resources.organization.singular'))->relationship('organization', 'name'),
            ])
            ->recordActions([ViewAction::make()])
            ->defaultSort('issued_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInvoices::route('/'),
            'view' => Pages\ViewInvoice::route('/{record}'),
        ];
    }
}

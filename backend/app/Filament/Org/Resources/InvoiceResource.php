<?php

namespace App\Filament\Org\Resources;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Billing\Enums\InvoiceKind;
use App\Domains\Billing\Enums\InvoiceStatus;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Concerns\InvoiceSchema;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\InvoiceResource\Pages;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** The organization's invoices: download, record a payment, cancel an unpaid one. */
class InvoiceResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = Invoice::class;

    protected static string $translationKey = 'invoice';

    protected static ?string $navigationGroupKey = 'billing';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'number';

    public static function canAccess(): bool
    {
        $organization = tenant();
        $user = auth()->user();

        return $organization instanceof Organization && $user !== null
            && app(AccessManager::class)->can($user, $organization, Permission::BillingManage);
    }

    public static function canViewAny(): bool
    {
        return static::canAccess();
    }

    public static function canView(Model $record): bool
    {
        return static::canAccess();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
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
            ->columns(InvoiceSchema::columns(withOrganization: false))
            ->filters([
                SelectFilter::make('status')->label(__('fields.status'))->options(InvoiceStatus::class),
                SelectFilter::make('kind')->label(__('fields.invoice_kind'))->options(InvoiceKind::class),
                SelectFilter::make('farm_id')->label(__('fields.farm'))->relationship('farm', 'name'),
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

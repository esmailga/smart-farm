<?php

namespace App\Domains\Billing\Notifications;

use App\Domains\Tenancy\Models\Organization;
use App\Filament\Org\Pages\Billing;
use App\Filament\Org\Resources\InvoiceResource;

/** Links into the organization panel's billing screens. */
final class BillingLinks
{
    public static function billing(string $organizationId): ?string
    {
        $organization = Organization::query()->find($organizationId);

        return $organization ? Billing::getUrl(panel: 'org', tenant: $organization) : null;
    }

    public static function invoices(string $organizationId): ?string
    {
        $organization = Organization::query()->find($organizationId);

        return $organization ? InvoiceResource::getUrl('index', panel: 'org', tenant: $organization) : null;
    }
}

<?php

namespace App\Domains\Tenancy\Concerns;

use App\Domains\Tenancy\Exceptions\MissingOrganizationException;
use App\Domains\Tenancy\Models\Organization;
use App\Domains\Tenancy\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tenant-owned model: scoped to the current organization and stamped with it on create.
 *
 * Fails closed on writes: creating a record with no organization (neither set
 * explicitly nor available from the tenant context) throws instead of saving an
 * orphan row that could leak across tenants.
 *
 * @property string $organization_id
 * @property-read Organization $organization
 *
 * @mixin Model
 */
trait BelongsToOrganization
{
    public static function bootBelongsToOrganization(): void
    {
        static::addGlobalScope(new OrganizationScope);

        static::creating(function (Model $model): void {
            if (! $model->getAttribute('organization_id') && tenancy()->initialized) {
                $model->setAttribute('organization_id', tenant()->getTenantKey());
            }

            if (! $model->getAttribute('organization_id')) {
                throw MissingOrganizationException::for($model);
            }
        });

        static::updating(function (Model $model): void {
            // A record can never be moved to another organization.
            if ($model->isDirty('organization_id') && $model->getOriginal('organization_id') !== null) {
                throw MissingOrganizationException::cannotMove($model);
            }
        });
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}

<?php

namespace App\Domains\Tenancy\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Restricts queries to the current organization (tenant) when tenancy is initialized.
 *
 * Outside a tenant context (platform admin panel, console, queued platform jobs) the
 * scope does not filter; those entry points are protected by their own authorization.
 */
class OrganizationScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (! tenancy()->initialized) {
            return;
        }

        $builder->where($model->qualifyColumn('organization_id'), tenant()->getTenantKey());
    }
}

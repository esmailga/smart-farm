<?php

namespace App\Domains\Access\Services;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\Role;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\Models\Role as RoleModel;
use Spatie\Permission\PermissionRegistrar;

/**
 * Central place for role/permission questions, always evaluated inside one organization.
 */
class AccessManager
{
    public function __construct(private readonly PermissionRegistrar $registrar) {}

    /** Creates / updates the global role and permission definitions. Idempotent. */
    public function syncDefinitions(): void
    {
        $this->registrar->forgetCachedPermissions();
        $previousTeam = $this->registrar->getPermissionsTeamId();
        $this->registrar->setPermissionsTeamId(null);

        foreach (Permission::cases() as $permission) {
            PermissionModel::findOrCreate($permission->value, 'web');
        }

        foreach (Role::cases() as $role) {
            /** @var RoleModel $model */
            $model = RoleModel::query()->firstOrCreate(
                ['name' => $role->value, 'guard_name' => 'web', 'organization_id' => null],
            );
            $model->syncPermissions(array_map(fn (Permission $p) => $p->value, $role->permissions()));
        }

        $this->registrar->setPermissionsTeamId($previousTeam);
        $this->registrar->forgetCachedPermissions();
    }

    public function assignRole(User $user, Organization $organization, Role $role): void
    {
        $this->inOrganization($organization, fn () => $user->assignRole($role->value), $user);
    }

    public function can(User $user, Organization $organization, Permission $permission): bool
    {
        if (! $user->canAccessTenant($organization)) {
            return false;
        }

        return $this->inOrganization($organization, fn () => $user->hasPermissionTo($permission->value), $user);
    }

    /**
     * Owners and managers see every farm of the organization; everyone else
     * only the farms they are assigned to.
     */
    public function canAccessFarm(User $user, Farm $farm): bool
    {
        /** @var Organization $organization */
        $organization = Organization::query()->findOrFail($farm->organization_id);

        if (! $user->canAccessTenant($organization)) {
            return false;
        }

        $seesAll = $this->inOrganization(
            $organization,
            fn () => $user->hasAnyRole([Role::OrgOwner->value, Role::FarmManager->value]),
            $user,
        );

        return $seesAll || $user->farms()->whereKey($farm->getKey())->exists();
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function inOrganization(Organization $organization, callable $callback, ?User $user = null): mixed
    {
        $previous = $this->registrar->getPermissionsTeamId();
        $this->registrar->setPermissionsTeamId($organization->getKey());
        // Loaded role/permission relations belong to whatever team was active before.
        $user?->unsetRelation('roles')->unsetRelation('permissions');

        try {
            return $callback();
        } finally {
            $this->registrar->setPermissionsTeamId($previous);
            $user?->unsetRelation('roles')->unsetRelation('permissions');
        }
    }
}

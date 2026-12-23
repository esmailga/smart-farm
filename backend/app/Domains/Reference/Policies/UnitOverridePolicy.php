<?php

namespace App\Domains\Reference\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\Role;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Reference\Models\UnitOverride;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;

/**
 * Who may change the size of a local unit:
 *  - platform admins: everything (global, any organization, any farm)
 *  - organization owners: organization-wide values and any farm
 *  - farm managers: values for farms they can access
 */
class UnitOverridePolicy
{
    public function __construct(private readonly AccessManager $access) {}

    public function before(User $user): ?bool
    {
        return $user->is_platform_admin ? true : null;
    }

    public function viewAny(User $user): bool
    {
        $organization = tenant();

        return $organization instanceof Organization && $this->access->can($user, $organization, Permission::FarmsView);
    }

    public function create(User $user): bool
    {
        $organization = tenant();

        return $organization instanceof Organization && $this->access->can($user, $organization, Permission::UnitsManage);
    }

    public function update(User $user, UnitOverride $override): bool
    {
        return $this->canSetFor($user, $this->access->organizationOrFail($override->organization_id), $override->farm_id);
    }

    public function delete(User $user, UnitOverride $override): bool
    {
        return $this->update($user, $override);
    }

    /** Organization-wide values (farm null) need the owner role; farm values need farm access. */
    public function canSetFor(User $user, Organization $organization, ?string $farmId): bool
    {
        if ($user->is_platform_admin) {
            return true;
        }

        if (! $this->access->can($user, $organization, Permission::UnitsManage)) {
            return false;
        }

        if ($farmId === null) {
            return $this->access->inOrganization($organization, fn () => $user->hasRole(Role::OrgOwner->value), $user);
        }

        $farm = Farm::query()->withoutGlobalScopes()->where('organization_id', $organization->id)->find($farmId);

        return $farm !== null && $this->access->canAccessFarm($user, $farm);
    }
}

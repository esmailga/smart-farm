<?php

namespace App\Domains\Farms\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;

class FarmPolicy
{
    public function __construct(private readonly AccessManager $access) {}

    public function before(User $user): ?bool
    {
        return $user->is_platform_admin ? true : null;
    }

    public function viewAny(User $user): bool
    {
        $organization = tenant();

        return $organization instanceof Organization
            && $this->access->can($user, $organization, Permission::FarmsView);
    }

    public function view(User $user, Farm $farm): bool
    {
        return $this->access->canAccessFarm($user, $farm)
            && $this->access->can($user, $this->organizationOf($farm), Permission::FarmsView);
    }

    public function create(User $user): bool
    {
        $organization = tenant();

        return $organization instanceof Organization
            && $this->access->can($user, $organization, Permission::FarmsManage);
    }

    public function update(User $user, Farm $farm): bool
    {
        return $this->access->canAccessFarm($user, $farm)
            && $this->access->can($user, $this->organizationOf($farm), Permission::FarmsManage);
    }

    public function delete(User $user, Farm $farm): bool
    {
        return $this->update($user, $farm);
    }

    public function deleteAny(User $user): bool
    {
        return $this->create($user);
    }

    private function organizationOf(Farm $farm): Organization
    {
        /** @var Organization */
        return Organization::query()->findOrFail($farm->organization_id);
    }
}

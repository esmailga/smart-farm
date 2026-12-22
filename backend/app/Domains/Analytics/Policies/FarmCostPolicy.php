<?php

namespace App\Domains\Analytics\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Analytics\Models\FarmCost;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;

/** Costs, cost per kg and profit: the owner and farm managers, unless the owner changes it for a member. */
class FarmCostPolicy
{
    public function __construct(private readonly AccessManager $access) {}

    public function before(User $user): ?bool
    {
        return $user->is_platform_admin ? true : null;
    }

    public function viewAny(User $user): bool
    {
        return $this->can($user, Permission::CostsView);
    }

    public function view(User $user, FarmCost $cost): bool
    {
        return $this->onFarm($user, $cost, Permission::CostsView);
    }

    public function create(User $user): bool
    {
        return $this->can($user, Permission::CostsManage);
    }

    public function update(User $user, FarmCost $cost): bool
    {
        return $this->onFarm($user, $cost, Permission::CostsManage);
    }

    public function delete(User $user, FarmCost $cost): bool
    {
        return $this->update($user, $cost);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function viewFarm(User $user, Farm $farm): bool
    {
        return $this->access->canOnFarm($user, $farm, Permission::CostsView);
    }

    public function manageFarm(User $user, Farm $farm): bool
    {
        return $this->access->canOnFarm($user, $farm, Permission::CostsManage);
    }

    private function onFarm(User $user, FarmCost $cost, Permission $permission): bool
    {
        $farm = Farm::query()->find($cost->farm_id);

        return $farm !== null && $this->access->canOnFarm($user, $farm, $permission);
    }

    private function can(User $user, Permission $permission): bool
    {
        $organization = tenant();

        return $organization instanceof Organization && $this->access->can($user, $organization, $permission);
    }
}

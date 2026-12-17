<?php

namespace App\Domains\Irrigation\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Irrigation\Models\IrrigationPlan;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;

/**
 * Irrigation plans are written and changed by owners, farm managers, agricultural doctors and
 * engineers with access to the farm, and seen by everyone on the farm.
 */
class IrrigationPlanPolicy
{
    public function __construct(private readonly AccessManager $access) {}

    public function before(User $user): ?bool
    {
        return $user->is_platform_admin ? true : null;
    }

    public function viewAny(User $user): bool
    {
        return $this->can($user, Permission::FarmsView);
    }

    public function view(User $user, IrrigationPlan $plan): bool
    {
        return $this->onFarm($user, $plan, Permission::FarmsView);
    }

    public function create(User $user): bool
    {
        return $this->can($user, Permission::IrrigationManage);
    }

    public function update(User $user, IrrigationPlan $plan): bool
    {
        return $this->onFarm($user, $plan, Permission::IrrigationManage);
    }

    public function delete(User $user, IrrigationPlan $plan): bool
    {
        return $this->update($user, $plan);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    /** Whether the user may write plans for this farm. */
    public function manageFarm(User $user, Farm $farm): bool
    {
        $organization = Organization::query()->find($farm->organization_id);

        return $organization !== null && $this->access->can($user, $organization, Permission::IrrigationManage)
            && $this->access->canAccessFarm($user, $farm);
    }

    private function onFarm(User $user, IrrigationPlan $plan, Permission $permission): bool
    {
        $farm = Farm::query()->withoutGlobalScopes()->find($plan->farm_id);
        $organization = $farm ? Organization::query()->find($farm->organization_id) : null;

        return $farm !== null && $organization !== null
            && (! tenancy()->initialized || tenant()->getTenantKey() === $organization->getKey())
            && $this->access->can($user, $organization, $permission)
            && $this->access->canAccessFarm($user, $farm);
    }

    private function can(User $user, Permission $permission): bool
    {
        $organization = tenant();

        return $organization instanceof Organization && $this->access->can($user, $organization, $permission);
    }
}

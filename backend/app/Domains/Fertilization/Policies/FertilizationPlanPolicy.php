<?php

namespace App\Domains\Fertilization\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;

/**
 * Plans are written and changed by owners, farm managers, agricultural doctors and engineers
 * with access to the farm; approved by doctors and engineers; seen by everyone on the farm.
 */
class FertilizationPlanPolicy
{
    public function __construct(private readonly AccessManager $access) {}

    public function before(User $user): ?bool
    {
        return $user->is_platform_admin ? true : null;
    }

    public function viewAny(User $user): bool
    {
        return $this->can($user, Permission::FertilizationView);
    }

    public function view(User $user, FertilizationPlan $plan): bool
    {
        return $this->onFarm($user, $plan, Permission::FertilizationView);
    }

    public function create(User $user): bool
    {
        return $this->can($user, Permission::FertilizationManage);
    }

    public function update(User $user, FertilizationPlan $plan): bool
    {
        return $this->onFarm($user, $plan, Permission::FertilizationManage);
    }

    public function delete(User $user, FertilizationPlan $plan): bool
    {
        return $this->update($user, $plan);
    }

    public function approve(User $user, FertilizationPlan $plan): bool
    {
        return $this->onFarm($user, $plan, Permission::FertilizationApprove);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    /** Whether the user may see this farm's plans. */
    public function viewFarm(User $user, Farm $farm): bool
    {
        return $this->access->canOnFarm($user, $farm, Permission::FertilizationView);
    }

    /** Whether the user may write plans for this farm. */
    public function manageFarm(User $user, Farm $farm): bool
    {
        return $this->access->canOnFarm($user, $farm, Permission::FertilizationManage);
    }

    private function onFarm(User $user, FertilizationPlan $plan, Permission $permission): bool
    {
        $farm = Farm::query()->withoutGlobalScopes()->find($plan->farm_id);
        $organization = $farm ? Organization::query()->find($farm->organization_id) : null;

        return $farm !== null && $organization !== null
            && (! tenancy()->initialized || tenant()->getTenantKey() === $organization->getKey())
            && $this->access->canOnFarm($user, $farm, $permission);
    }

    private function can(User $user, Permission $permission): bool
    {
        $organization = tenant();

        return $organization instanceof Organization && $this->access->can($user, $organization, $permission);
    }
}

<?php

namespace App\Domains\Inventory\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Inventory\Models\Harvest;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;

/** Harvests are logged by anyone with harvests.record who can reach the farm. */
class HarvestPolicy
{
    public function __construct(private readonly AccessManager $access) {}

    public function before(User $user, string $ability): ?bool
    {
        // Overriding a pre-harvest interval is the farm owner's call, not the platform's.
        return $user->is_platform_admin && $ability !== 'overridePhi' ? true : null;
    }

    public function record(User $user, Farm $farm): bool
    {
        $organization = Organization::query()->find($farm->organization_id);

        return $organization !== null
            && $this->access->can($user, $organization, Permission::HarvestsRecord)
            && $this->access->canAccessFarm($user, $farm);
    }

    /** Harvest while a spray's pre-harvest interval still runs (the reason is logged). */
    public function overridePhi(User $user, Farm $farm): bool
    {
        $organization = Organization::query()->find($farm->organization_id);

        return $organization !== null
            && $this->access->can($user, $organization, Permission::HarvestsOverridePhi)
            && $this->access->canAccessFarm($user, $farm);
    }

    public function view(User $user, Harvest $harvest): bool
    {
        $farm = Farm::query()->withoutGlobalScopes()->find($harvest->farm_id);

        return $farm !== null && $this->access->canAccessFarm($user, $farm);
    }
}

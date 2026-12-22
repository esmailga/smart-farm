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
        return $this->access->canOnFarm($user, $farm, Permission::HarvestsRecord);
    }

    /** Harvest while a spray's pre-harvest interval still runs (the reason is logged). */
    public function overridePhi(User $user, Farm $farm): bool
    {
        return $this->access->canOnFarm($user, $farm, Permission::HarvestsOverridePhi);
    }

    /** Plan harvests and send harvest tasks to picking crews. */
    public function plan(User $user, Farm $farm): bool
    {
        return $this->allowed($user, $farm, Permission::HarvestsPlan);
    }

    /** Cancel a harvest logged by mistake, or correct a lot's weight. */
    public function correct(User $user, Farm $farm): bool
    {
        return $this->allowed($user, $farm, Permission::HarvestsCorrect);
    }

    /** Sell a lot from its page. */
    public function sellLot(User $user, Farm $farm): bool
    {
        return $this->allowed($user, $farm, Permission::SalesRecord);
    }

    /** Spoil or use a lot from its page. */
    public function adjustLot(User $user, Farm $farm): bool
    {
        $organization = Organization::query()->find($farm->organization_id);

        return $organization !== null && $this->access->can($user, $organization, Permission::StockAdjust)
            && $this->access->canOpenFarm($user, $farm);
    }

    /** Sell, spoil or use a lot: whoever may do at least one of these. */
    public function moveLot(User $user, Farm $farm): bool
    {
        return $this->sellLot($user, $farm) || $this->adjustLot($user, $farm);
    }

    /** See the farm's harvests and lots. */
    public function viewFarm(User $user, Farm $farm): bool
    {
        return $this->access->canOnFarm($user, $farm, Permission::HarvestsView);
    }

    private function allowed(User $user, Farm $farm, Permission $permission): bool
    {
        $organization = Organization::query()->find($farm->organization_id);

        return $organization !== null && $this->access->canOnFarm($user, $farm, $permission);
    }

    public function view(User $user, Harvest $harvest): bool
    {
        $farm = Farm::query()->withoutGlobalScopes()->find($harvest->farm_id);

        return $farm !== null && $this->access->canOnFarm($user, $farm, Permission::HarvestsView);
    }
}

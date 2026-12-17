<?php

namespace App\Domains\Harvest\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Models\Farm;
use App\Domains\Harvest\Models\Fruit;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;

/**
 * Fruit counts and sample fruits come with the fruit tracking module (an add-on).
 * Anyone who can reach the farm sees them; workers, supervisors, farm managers and
 * owners record them.
 */
class FruitPolicy
{
    public function __construct(
        private readonly AccessManager $access,
        private readonly Entitlements $entitlements,
    ) {}

    public function viewFruit(User $user, Farm $farm): bool
    {
        return $this->entitlements->enabled($farm, FeatureCode::FruitTracking)
            && ($user->is_platform_admin || $this->access->canAccessFarm($user, $farm));
    }

    public function recordFruit(User $user, Farm $farm): bool
    {
        if (! $this->entitlements->enabled($farm, FeatureCode::FruitTracking)) {
            return false;
        }
        if ($user->is_platform_admin) {
            return true;
        }
        $organization = Organization::query()->find($farm->organization_id);

        return $organization !== null
            && $this->access->can($user, $organization, Permission::FruitRecord)
            && $this->access->canAccessFarm($user, $farm);
    }

    public function view(User $user, Fruit $fruit): bool
    {
        $farm = Farm::query()->withoutGlobalScopes()->find($fruit->farm_id);

        return $farm !== null && $this->viewFruit($user, $farm);
    }
}

<?php

namespace App\Domains\Irrigation\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Irrigation\Models\Watering;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;

/** Waterings are recorded by anyone who may record irrigation on the farm, and seen by everyone on it. */
class WateringPolicy
{
    public function __construct(private readonly AccessManager $access) {}

    public function before(User $user): ?bool
    {
        return $user->is_platform_admin ? true : null;
    }

    public function record(User $user, Farm $farm): bool
    {
        $organization = Organization::query()->find($farm->organization_id);

        return $organization !== null
            && $this->access->can($user, $organization, Permission::IrrigationRecord)
            && $this->access->canAccessFarm($user, $farm);
    }

    public function view(User $user, Watering $watering): bool
    {
        $farm = Farm::query()->withoutGlobalScopes()->find($watering->farm_id);

        return $farm !== null && $this->access->canAccessFarm($user, $farm);
    }

    public function update(): bool
    {
        return false;
    }

    public function delete(): bool
    {
        return false;
    }
}

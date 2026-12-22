<?php

namespace App\Domains\Calendar\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Calendar\Models\StageObservation;
use App\Domains\Farms\Models\Farm;
use App\Models\User;

/** Growth stages are recorded by anyone with stages.record who can reach the farm. */
class StageObservationPolicy
{
    public function __construct(private readonly AccessManager $access) {}

    public function before(User $user): ?bool
    {
        return $user->is_platform_admin ? true : null;
    }

    public function record(User $user, Farm $farm): bool
    {
        return $this->access->canOnFarm($user, $farm, Permission::StagesRecord);
    }

    public function view(User $user, StageObservation $observation): bool
    {
        $farm = Farm::query()->withoutGlobalScopes()->find($observation->farm_id);

        return $farm !== null && $this->access->canOnFarm($user, $farm, Permission::StagesView);
    }
}

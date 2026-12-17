<?php

namespace App\Domains\Farms\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;

/**
 * Stems of banana mats and desuckering rounds are field records: whoever records
 * growth stages on a farm (workers included) records them too.
 */
class PlantStemPolicy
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
            && $this->access->can($user, $organization, Permission::StagesRecord)
            && $this->access->canAccessFarm($user, $farm);
    }
}

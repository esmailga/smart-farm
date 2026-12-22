<?php

namespace App\Domains\Fertilization\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Fertilization\Models\FertilizerApplication;
use App\Models\User;

/** Applications are recorded by people with fertilization.apply on the farm; recorded ones never change. */
class FertilizerApplicationPolicy
{
    public function __construct(private readonly AccessManager $access) {}

    public function before(User $user): ?bool
    {
        return $user->is_platform_admin ? true : null;
    }

    public function record(User $user, Farm $farm): bool
    {
        return $this->access->canOnFarm($user, $farm, Permission::FertilizationApply);
    }

    public function view(User $user, FertilizerApplication $application): bool
    {
        $farm = Farm::query()->withoutGlobalScopes()->find($application->farm_id);

        return $farm !== null && $this->access->canOnFarm($user, $farm, Permission::FertilizationView);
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

<?php

namespace App\Domains\Farms\Policies;

use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/** Land units follow their farm: view the farm to see them, manage the farm to change them. */
class LandUnitPolicy
{
    public function view(User $user, LandUnit $unit): bool
    {
        return Gate::forUser($user)->allows('view', $this->farm($unit));
    }

    public function update(User $user, LandUnit $unit): bool
    {
        return Gate::forUser($user)->allows('update', $this->farm($unit));
    }

    public function delete(User $user, LandUnit $unit): bool
    {
        return $this->update($user, $unit);
    }

    private function farm(LandUnit $unit): Farm
    {
        /** @var Farm */
        return app(AccessManager::class)->farmOrFail($unit->farm_id);
    }
}

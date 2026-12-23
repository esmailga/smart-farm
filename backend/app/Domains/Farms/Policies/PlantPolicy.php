<?php

namespace App\Domains\Farms\Policies;

use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Plant;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/** Plants follow their farm: view the farm to see them, manage the farm to change them. */
class PlantPolicy
{
    public function view(User $user, Plant $plant): bool
    {
        return Gate::forUser($user)->allows('view', $this->farm($plant));
    }

    public function update(User $user, Plant $plant): bool
    {
        return Gate::forUser($user)->allows('update', $this->farm($plant));
    }

    public function delete(User $user, Plant $plant): bool
    {
        return $this->update($user, $plant);
    }

    private function farm(Plant $plant): Farm
    {
        /** @var Farm */
        return app(AccessManager::class)->farmOrFail($plant->farm_id);
    }
}

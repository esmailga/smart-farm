<?php

namespace App\Domains\Irrigation\Policies;

use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Irrigation\Models\IrrigationAsset;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/** Irrigation assets follow their farm, like areas: view the farm to see them, manage it to change them. */
class IrrigationAssetPolicy
{
    public function view(User $user, IrrigationAsset $asset): bool
    {
        return Gate::forUser($user)->allows('view', $this->farm($asset));
    }

    public function update(User $user, IrrigationAsset $asset): bool
    {
        return Gate::forUser($user)->allows('update', $this->farm($asset));
    }

    public function delete(User $user, IrrigationAsset $asset): bool
    {
        return $this->update($user, $asset);
    }

    private function farm(IrrigationAsset $asset): Farm
    {
        /** @var Farm */
        return app(AccessManager::class)->farmOrFail($asset->farm_id);
    }
}

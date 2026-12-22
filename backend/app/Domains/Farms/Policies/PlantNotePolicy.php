<?php

namespace App\Domains\Farms\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\PlantNote;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Anyone who records growth stages on a farm can add notes and photos to its plants.
 * A note is removed by its author, or by someone who manages the farm.
 */
class PlantNotePolicy
{
    public function __construct(private readonly AccessManager $access) {}

    public function before(User $user): ?bool
    {
        return $user->is_platform_admin ? true : null;
    }

    public function create(User $user, Farm $farm): bool
    {
        return $this->access->canOnFarm($user, $farm, Permission::StagesRecord);
    }

    public function view(User $user, PlantNote $note): bool
    {
        $farm = Farm::query()->withoutGlobalScopes()->find($note->farm_id);

        return $farm !== null && Gate::forUser($user)->allows('view', $farm);
    }

    public function delete(User $user, PlantNote $note): bool
    {
        $farm = Farm::query()->withoutGlobalScopes()->find($note->farm_id);
        if ($farm === null || ! $this->access->canOpenFarm($user, $farm)) {
            return false;
        }

        return $note->created_by === $user->id || Gate::forUser($user)->allows('update', $farm);
    }
}

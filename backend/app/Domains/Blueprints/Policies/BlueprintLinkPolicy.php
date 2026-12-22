<?php

namespace App\Domains\Blueprints\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Blueprints\Models\BlueprintLink;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/** Whoever can edit the client's record decides what it takes from the blueprint. */
class BlueprintLinkPolicy
{
    public function __construct(private readonly AccessManager $access) {}

    public function viewAny(User $user): bool
    {
        $organization = tenant();

        return $organization instanceof Organization && collect([
            Permission::CatalogueManage, Permission::FarmsManage, Permission::FertilizationManage, Permission::IrrigationManage,
        ])->contains(fn (Permission $permission) => $this->access->can($user, $organization, $permission));
    }

    public function view(User $user, BlueprintLink $link): bool
    {
        return $this->update($user, $link);
    }

    public function update(User $user, BlueprintLink $link): bool
    {
        $subject = $link->organization_id === tenant()?->getTenantKey() ? $link->subject() : null;

        return $subject !== null && Gate::forUser($user)->allows('update', $subject);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function delete(User $user, BlueprintLink $link): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}

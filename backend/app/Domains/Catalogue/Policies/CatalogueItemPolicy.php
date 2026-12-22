<?php

namespace App\Domains\Catalogue\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Crops, varieties and rootstocks. Everyone in an organization can read the
 * catalogue; members with catalogue.manage add their own items and customise
 * global ones. Only platform admins change global items.
 */
class CatalogueItemPolicy
{
    public function __construct(private readonly AccessManager $access) {}

    public function before(User $user): ?bool
    {
        return $user->is_platform_admin ? true : null;
    }

    public function viewAny(User $user): bool
    {
        return $this->can($user, Permission::CatalogueView);
    }

    public function view(User $user, Model $item): bool
    {
        return $this->visible($item) && $this->can($user, Permission::CatalogueView);
    }

    public function create(User $user): bool
    {
        return $this->can($user, $this->managePermission());
    }

    /** Customise a global item: make the organization's own copy. */
    public function customize(User $user, Model $item): bool
    {
        return $item->getAttribute('organization_id') === null && $this->can($user, $this->managePermission());
    }

    public function update(User $user, Model $item): bool
    {
        return $this->owned($item) && $this->can($user, $this->managePermission());
    }

    public function delete(User $user, Model $item): bool
    {
        return $this->update($user, $item);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    /** Permission to add, customise, change and remove the organization's own items. */
    protected function managePermission(): Permission
    {
        return Permission::CatalogueManage;
    }

    private function can(User $user, Permission $permission): bool
    {
        $organization = tenant();

        return $organization instanceof Organization && $this->access->can($user, $organization, $permission);
    }

    private function owned(Model $item): bool
    {
        $organization = tenant();

        return $organization instanceof Organization && $item->getAttribute('organization_id') === $organization->getKey();
    }

    private function visible(Model $item): bool
    {
        return $item->getAttribute('organization_id') === null || $this->owned($item);
    }
}

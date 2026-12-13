<?php

namespace App\Domains\Access\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Base policy for tenant-owned records guarded by one "view" and one "manage" permission.
 * Platform admins may do everything; everyone else needs the permission in the
 * record's organization.
 */
abstract class OrganizationPermissionPolicy
{
    public function __construct(protected readonly AccessManager $access) {}

    abstract protected function viewPermission(): Permission;

    abstract protected function managePermission(): Permission;

    public function before(User $user): ?bool
    {
        return $user->is_platform_admin ? true : null;
    }

    public function viewAny(User $user): bool
    {
        return $this->allowedInCurrent($user, $this->viewPermission());
    }

    public function view(User $user, Model $record): bool
    {
        return $this->allowedFor($user, $record, $this->viewPermission());
    }

    public function create(User $user): bool
    {
        return $this->allowedInCurrent($user, $this->managePermission());
    }

    public function update(User $user, Model $record): bool
    {
        return $this->allowedFor($user, $record, $this->managePermission());
    }

    public function delete(User $user, Model $record): bool
    {
        return $this->allowedFor($user, $record, $this->managePermission());
    }

    public function deleteAny(User $user): bool
    {
        return $this->allowedInCurrent($user, $this->managePermission());
    }

    protected function allowedInCurrent(User $user, Permission $permission): bool
    {
        $organization = tenant();

        return $organization instanceof Organization && $this->access->can($user, $organization, $permission);
    }

    protected function allowedFor(User $user, Model $record, Permission $permission): bool
    {
        $organization = Organization::query()->find($record->getAttribute('organization_id'));

        return $organization instanceof Organization && $this->access->can($user, $organization, $permission);
    }
}

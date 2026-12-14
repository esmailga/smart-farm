<?php

namespace App\Domains\Equipment\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** The platform equipment types are read-only for organizations; they manage their own next to them. */
class EquipmentTypePolicy
{
    public function __construct(private readonly AccessManager $access) {}

    public function before(User $user): ?bool
    {
        return $user->is_platform_admin ? true : null;
    }

    public function viewAny(User $user): bool
    {
        return $this->can($user, Permission::EquipmentView);
    }

    public function view(User $user, Model $type): bool
    {
        return ($type->getAttribute('organization_id') === null || $this->owned($type)) && $this->can($user, Permission::EquipmentView);
    }

    public function create(User $user): bool
    {
        return $this->can($user, Permission::EquipmentManage);
    }

    public function update(User $user, Model $type): bool
    {
        return $this->owned($type) && $this->can($user, Permission::EquipmentManage);
    }

    public function delete(User $user, Model $type): bool
    {
        return $this->update($user, $type);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    private function can(User $user, Permission $permission): bool
    {
        $organization = tenant();

        return $organization instanceof Organization && $this->access->can($user, $organization, $permission);
    }

    private function owned(Model $type): bool
    {
        $organization = tenant();

        return $organization instanceof Organization && $type->getAttribute('organization_id') === $organization->getKey();
    }
}

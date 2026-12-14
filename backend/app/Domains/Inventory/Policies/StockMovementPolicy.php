<?php

namespace App\Domains\Inventory\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Policies\OrganizationPermissionPolicy;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** The stock ledger can be added to, never changed: corrections are adjustments. */
class StockMovementPolicy extends OrganizationPermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::InventoryView;
    }

    protected function managePermission(): Permission
    {
        return Permission::InventoryManage;
    }

    public function before(User $user): ?bool
    {
        return null;
    }

    public function update(User $user, Model $record): bool
    {
        return false;
    }

    public function delete(User $user, Model $record): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function create(User $user): bool
    {
        return $user->is_platform_admin || parent::create($user);
    }

    public function viewAny(User $user): bool
    {
        return $user->is_platform_admin || parent::viewAny($user);
    }

    public function view(User $user, Model $record): bool
    {
        return $user->is_platform_admin || parent::view($user, $record);
    }
}

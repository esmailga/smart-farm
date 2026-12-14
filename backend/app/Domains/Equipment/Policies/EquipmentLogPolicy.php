<?php

namespace App\Domains\Equipment\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Policies\OrganizationPermissionPolicy;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Hour readings and maintenance logs. Added by members with equipment.log, never edited:
 * maintenance takes parts from stock, so a mistake is corrected with a stock adjustment.
 */
class EquipmentLogPolicy extends OrganizationPermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::EquipmentView;
    }

    protected function managePermission(): Permission
    {
        return Permission::EquipmentLog;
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
}

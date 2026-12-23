<?php

namespace App\Domains\Equipment\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Policies\OrganizationPermissionPolicy;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Equipment\Models\Equipment;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;

class EquipmentPolicy extends OrganizationPermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::EquipmentView;
    }

    protected function managePermission(): Permission
    {
        return Permission::EquipmentManage;
    }

    /** Record hour meter readings and maintenance: needs equipment.log and, for a farm's machine, access to that farm. */
    public function log(User $user, Equipment $equipment): bool
    {
        $organization = app(AccessManager::class)->organization($equipment->organization_id);
        if (! $organization instanceof Organization || ! $this->access->can($user, $organization, Permission::EquipmentLog)) {
            return false;
        }
        $farm = app(AccessManager::class)->farm($equipment->farm_id);

        return $farm === null || $this->access->canOnFarm($user, $farm, Permission::EquipmentLog);
    }
}

<?php

namespace App\Domains\Inventory\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Policies\OrganizationPermissionPolicy;

class InventoryItemPolicy extends OrganizationPermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::InventoryView;
    }

    protected function managePermission(): Permission
    {
        return Permission::InventoryManage;
    }
}

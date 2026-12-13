<?php

namespace App\Domains\Farms\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Policies\OrganizationPermissionPolicy;

class SeasonPolicy extends OrganizationPermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::FarmsView;
    }

    protected function managePermission(): Permission
    {
        return Permission::SeasonsManage;
    }
}

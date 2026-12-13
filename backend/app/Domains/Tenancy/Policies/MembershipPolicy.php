<?php

namespace App\Domains\Tenancy\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Policies\OrganizationPermissionPolicy;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class MembershipPolicy extends OrganizationPermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::MembersView;
    }

    protected function managePermission(): Permission
    {
        return Permission::MembersManage;
    }

    /** Nobody can change their own membership (e.g. an owner suspending themselves). */
    public function update(User $user, Model $record): bool
    {
        return $record->getAttribute('user_id') !== $user->getKey() && parent::update($user, $record);
    }

    public function delete(User $user, Model $record): bool
    {
        return $record->getAttribute('user_id') !== $user->getKey() && parent::delete($user, $record);
    }
}

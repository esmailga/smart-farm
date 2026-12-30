<?php

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\Role;
use App\Domains\Access\Services\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Workers access the system through the offline mobile app only.
 * Resync role permissions and remove any per-member organization_panel.open grants on worker memberships.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(AccessManager::class)->syncDefinitions();

        $workerRoleId = DB::table('roles')
            ->where('name', Role::Worker->value)
            ->where('guard_name', 'web')
            ->value('id');

        if ($workerRoleId === null) {
            return;
        }

        DB::table('membership_permissions')
            ->where('permission', Permission::OrganizationPanelOpen->value)
            ->whereExists(function ($query) use ($workerRoleId): void {
                $query->select(DB::raw(1))
                    ->from('model_has_roles')
                    ->whereColumn('model_has_roles.model_id', 'membership_permissions.user_id')
                    ->whereColumn('model_has_roles.organization_id', 'membership_permissions.organization_id')
                    ->where('model_has_roles.role_id', $workerRoleId);
            })
            ->delete();
    }

    public function down(): void
    {
        app(AccessManager::class)->syncDefinitions();
    }
};

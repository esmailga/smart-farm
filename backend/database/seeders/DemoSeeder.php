<?php

namespace Database\Seeders;

use App\Domains\Access\Enums\Role;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Local development data only (never runs in production):
 *   admin@example.test / password  -> platform administrator
 *   owner@example.test / password  -> owner of the "demo-farm" organization
 */
class DemoSeeder extends Seeder
{
    public function run(AccessManager $access): void
    {
        $admin = User::query()->firstOrCreate(['email' => 'admin@example.test'], [
            'name' => 'Platform Admin', 'password' => 'password', 'locale' => 'ar',
        ]);
        $admin->forceFill(['is_platform_admin' => true])->save();

        $organization = Organization::query()->firstOrCreate(['slug' => 'demo-farm'], [
            'name' => 'مزارع التجربة', 'default_locale' => 'ar',
        ]);

        $owner = User::query()->firstOrCreate(['email' => 'owner@example.test'], [
            'name' => 'مالك المزرعة', 'password' => 'password', 'locale' => 'ar',
        ]);
        $owner->organizations()->syncWithoutDetaching([$organization->id => ['membership_type' => 'member', 'status' => 'active']]);
        $owner->forceFill(['current_organization_id' => $organization->id])->save();
        $access->assignRole($owner, $organization, Role::OrgOwner);

        Farm::query()->withoutGlobalScopes()->firstOrCreate(
            ['organization_id' => $organization->id, 'code' => 'DEMO-1'],
            ['name' => 'المزرعة الرئيسية', 'timezone' => 'Asia/Aden', 'area_m2' => 50000],
        );
    }
}

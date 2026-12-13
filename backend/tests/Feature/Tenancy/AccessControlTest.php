<?php

namespace Tests\Feature\Tenancy;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\Role;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Tenancy\Models\Organization;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AccessControlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
    }

    #[Test]
    public function roles_apply_only_inside_their_organization(): void
    {
        $a = Organization::factory()->create();
        $b = Organization::factory()->create();
        $user = $this->memberOf($a, Role::OrgOwner);
        $user->organizations()->attach($b->id, ['membership_type' => 'member', 'status' => 'active']);
        app(AccessManager::class)->assignRole($user, $b, Role::Worker);

        $access = app(AccessManager::class);
        $this->assertTrue($access->can($user, $a, Permission::FarmsManage));
        $this->assertFalse($access->can($user, $b, Permission::FarmsManage));
        $this->assertTrue($access->can($user, $b, Permission::TasksExecute));
    }

    #[Test]
    public function workers_only_see_farms_assigned_to_them(): void
    {
        $organization = Organization::factory()->create();
        $assigned = $this->farmFor($organization);
        $other = $this->farmFor($organization);
        $worker = $this->memberOf($organization, Role::Worker);
        $worker->farms()->attach($assigned->id, ['id' => (string) Str::uuid7()]);

        $access = app(AccessManager::class);
        $this->assertTrue($access->canAccessFarm($worker, $assigned));
        $this->assertFalse($access->canAccessFarm($worker, $other));
    }

    #[Test]
    public function managers_see_every_farm_of_their_organization(): void
    {
        $organization = Organization::factory()->create();
        $farm = $this->farmFor($organization);
        $manager = $this->memberOf($organization, Role::FarmManager);

        $this->assertTrue(app(AccessManager::class)->canAccessFarm($manager, $farm));
    }

    #[Test]
    public function expired_consultants_lose_access(): void
    {
        $organization = Organization::factory()->create();
        $doctor = $this->memberOf($organization, Role::AgriDoctor, membership: [
            'membership_type' => 'consultant',
            'expires_at' => now()->subDay(),
        ]);

        $this->assertFalse($doctor->canAccessTenant($organization));
        $this->assertFalse(app(AccessManager::class)->can($doctor, $organization, Permission::HealthCasesView));
    }

    #[Test]
    public function active_consultants_have_their_role_permissions(): void
    {
        $organization = Organization::factory()->create();
        $doctor = $this->memberOf($organization, Role::AgriDoctor, membership: [
            'membership_type' => 'consultant',
            'expires_at' => now()->addMonth(),
        ]);

        $access = app(AccessManager::class);
        $this->assertTrue($access->can($doctor, $organization, Permission::PrescriptionsSign));
        $this->assertFalse($access->can($doctor, $organization, Permission::BillingManage));
    }

    #[Test]
    public function suspended_members_have_no_access(): void
    {
        $organization = Organization::factory()->create();
        $user = $this->memberOf($organization, Role::OrgOwner, membership: ['status' => 'suspended']);

        $this->assertFalse(app(AccessManager::class)->can($user, $organization, Permission::FarmsView));
    }
}

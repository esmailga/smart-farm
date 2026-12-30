<?php

namespace Tests\Feature\Tenancy;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\PermissionEffect;
use App\Domains\Access\Enums\PermissionScope;
use App\Domains\Access\Enums\Role;
use App\Domains\Access\Models\MembershipPermission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Services\HealthCases;
use App\Domains\Inventory\Enums\MovementType;
use App\Domains\Inventory\Models\StockMovement;
use App\Domains\Tenancy\Models\Membership;
use App\Domains\Tenancy\Models\Organization;
use App\Domains\Tenancy\Services\Members;
use App\Filament\Org\Resources\MembershipResource;
use App\Filament\Org\Resources\MembershipResource\Pages\EditMembership;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class MemberPermissionsTest extends TestCase
{
    private Organization $organization;

    private User $owner;

    private Farm $farmA;

    private Farm $farmB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create(['default_locale' => 'en']);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner);
        $this->farmA = $this->farmFor($this->organization, ['name' => 'Farm A']);
        $this->farmB = $this->farmFor($this->organization, ['name' => 'Farm B']);
    }

    /** A member of the given role who works on Farm A only. */
    private function onFarmA(Role $role, array $attributes = [], array $membership = []): User
    {
        $user = $this->memberOf($this->organization, $role, $attributes, $membership);
        $this->farmA->users()->attach($user->id, ['id' => (string) Str::uuid7()]);

        return $user;
    }

    private function membership(User $user, ?Organization $organization = null): Membership
    {
        return Membership::query()->where('organization_id', ($organization ?? $this->organization)->id)->where('user_id', $user->id)->firstOrFail();
    }

    /** @param array<string, array{allowed: bool, scope?: string|null}> $permissions */
    private function save(User $member, array $permissions): void
    {
        app(Members::class)->savePermissions($this->membership($member), $permissions, $this->owner);
    }

    private function inTenant(callable $callback): mixed
    {
        tenancy()->initialize($this->organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);
        try {
            return $callback();
        } finally {
            tenancy()->end();
        }
    }

    #[Test]
    public function every_role_keeps_what_it_could_open_before(): void
    {
        $access = app(AccessManager::class);
        foreach ([Role::FarmManager, Role::AgriDoctor, Role::AgriEngineer, Role::Supervisor, Role::Worker, Role::Viewer] as $role) {
            $member = $this->onFarmA($role);
            foreach (Role::moduleViews() as $permission) {
                $this->assertTrue($access->canOnFarm($member, $this->farmA, $permission), "{$role->value} {$permission->value}");
            }
        }
        $manager = $this->onFarmA(Role::FarmManager);
        foreach ([Permission::PurchasesRecord, Permission::SalesRecord, Permission::SalesViewPrices, Permission::StockAdjust] as $permission) {
            $this->assertTrue($access->can($manager, $this->organization, $permission), $permission->value);
        }
    }

    #[Test]
    public function a_removed_permission_blocks_a_member_whose_role_has_it(): void
    {
        $doctor = $this->onFarmA(Role::AgriDoctor);
        $access = app(AccessManager::class);
        $this->assertTrue($access->canOnFarm($doctor, $this->farmA, Permission::FertilizationManage));

        $this->save($doctor, [Permission::FertilizationManage->value => ['allowed' => false]]);

        $this->assertFalse($access->can($doctor, $this->organization, Permission::FertilizationManage));
        $this->assertFalse($access->canOnFarm($doctor, $this->farmA, Permission::FertilizationManage));
        $this->assertTrue($access->roleCan($doctor, $this->organization, Permission::FertilizationManage), 'the role itself is unchanged');
        $this->assertFalse(Gate::forUser($doctor)->allows('manageFarm', [FertilizationPlan::class, $this->farmA]));
    }

    #[Test]
    public function an_added_permission_applies_on_assigned_farms_or_on_every_farm(): void
    {
        $supervisor = $this->onFarmA(Role::Supervisor);
        $access = app(AccessManager::class);
        $this->assertFalse($access->canOnFarm($supervisor, $this->farmA, Permission::IrrigationManage));

        $this->save($supervisor, [Permission::IrrigationManage->value => ['allowed' => true, 'scope' => PermissionScope::AssignedFarms->value]]);
        $this->assertTrue($access->canOnFarm($supervisor, $this->farmA, Permission::IrrigationManage));
        $this->assertFalse($access->canOnFarm($supervisor, $this->farmB, Permission::IrrigationManage));
        $this->assertFalse($access->canOpenFarm($supervisor, $this->farmB));

        $this->save($supervisor, [Permission::MapView->value => ['allowed' => true, 'scope' => PermissionScope::AllFarms->value]]);
        $this->assertTrue($access->canOnFarm($supervisor, $this->farmB, Permission::MapView));
        $this->assertTrue($access->canOpenFarm($supervisor, $this->farmB));
        // Nothing else opens on the other farm.
        $this->assertFalse($access->canOnFarm($supervisor, $this->farmB, Permission::IrrigationManage));
        $this->assertFalse($access->canOnFarm($supervisor, $this->farmB, Permission::HarvestsView));

        $this->actingAs($supervisor)->get("/farms/{$this->farmB->id}/map")->assertOk();
        $this->actingAs($supervisor)->get("/farms/{$this->farmB->id}/harvests")->assertForbidden();
        $this->actingAs($supervisor)->get("/farms/{$this->farmB->id}/weather")->assertForbidden();

        $change = MembershipPermission::query()->where('permission', Permission::MapView->value)->firstOrFail();
        $this->assertSame(PermissionEffect::Added, $change->effect, 'the role has the map, but on every farm reaches further');
        $this->assertSame($this->owner->id, $change->set_by);
    }

    #[Test]
    public function without_the_map_permission_the_map_is_closed_and_other_pages_are_offered(): void
    {
        $supervisor = $this->onFarmA(Role::Supervisor);
        $this->actingAs($supervisor)->get("/farms/{$this->farmA->id}/map")->assertOk();

        $this->save($supervisor, [Permission::MapView->value => ['allowed' => false]]);

        $this->actingAs($supervisor)->get("/farms/{$this->farmA->id}/map")->assertForbidden();
        $this->actingAs($supervisor)->get("/farms/{$this->farmA->id}/map/features")->assertForbidden();
        $this->actingAs($supervisor)->get("/farms/{$this->farmA->id}/harvests")->assertOk();
        $this->actingAs($supervisor)->get('/farms')->assertOk()->assertInertia(fn ($page) => $page
            ->where('organizations.0.farms.0.links', fn ($links) => ! $links->contains('key', 'map') && $links->contains('key', 'harvests')));
    }

    #[Test]
    public function changes_in_one_organization_do_not_apply_in_another(): void
    {
        $other = Organization::factory()->create();
        $doctor = $this->onFarmA(Role::AgriDoctor);
        $doctor->organizations()->attach($other->id, ['id' => (string) Str::uuid7(), 'membership_type' => 'consultant', 'status' => 'active']);
        app(AccessManager::class)->assignRole($doctor, $other, Role::AgriDoctor);

        $this->save($doctor, [Permission::PrescriptionsSign->value => ['allowed' => false], Permission::ReportsExport->value => ['allowed' => true]]);

        $access = app(AccessManager::class);
        $this->assertFalse($access->can($doctor, $this->organization, Permission::PrescriptionsSign));
        $this->assertTrue($access->can($doctor, $this->organization, Permission::ReportsExport));
        $this->assertTrue($access->can($doctor, $other, Permission::PrescriptionsSign));
        $this->assertFalse($access->can($doctor, $other, Permission::ReportsExport));
    }

    #[Test]
    public function only_differences_from_the_role_are_stored_and_owner_only_permissions_are_ignored(): void
    {
        $engineer = $this->onFarmA(Role::AgriEngineer);
        $this->save($engineer, [
            Permission::FertilizationManage->value => ['allowed' => true],   // already in the role
            Permission::HealthCasesManage->value => ['allowed' => true],
            Permission::MembersManage->value => ['allowed' => true],         // owner-only
            Permission::BillingManage->value => ['allowed' => true],         // owner-only
        ]);

        $changes = app(Members::class)->permissionChanges($this->membership($engineer));
        $this->assertSame([Permission::HealthCasesManage->value], array_keys($changes));
        $this->assertFalse(app(AccessManager::class)->can($engineer, $this->organization, Permission::MembersManage));

        // Ticking it off again removes the change.
        $this->save($engineer, [Permission::HealthCasesManage->value => ['allowed' => false]]);
        $this->assertSame([], app(Members::class)->permissionChanges($this->membership($engineer)));
    }

    #[Test]
    public function the_owner_cannot_be_changed_and_a_new_role_clears_the_changes(): void
    {
        try {
            app(Members::class)->savePermissions($this->membership($this->owner), [Permission::FarmsView->value => ['allowed' => false]], $this->owner);
            $this->fail('The owner\'s permissions should be fixed.');
        } catch (ValidationException) {
            $this->assertTrue(app(AccessManager::class)->can($this->owner, $this->organization, Permission::FarmsView));
        }

        // A staff doctor; the role of one the platform provided is fixed.
        $doctor = $this->onFarmA(Role::AgriDoctor, [], ['provided' => false]);
        $this->save($doctor, [Permission::PrescriptionsSign->value => ['allowed' => false]]);
        app(Members::class)->update($this->membership($doctor), ['role' => Role::AgriEngineer->value, 'farm_ids' => [$this->farmA->id]]);
        $this->assertSame([], app(Members::class)->permissionChanges($this->membership($doctor)));
    }

    #[Test]
    public function a_doctor_without_case_management_stays_listed_but_cannot_be_assigned(): void
    {
        $this->subscribe($this->farmA, 'basic', ['agri_doctor']);
        $doctor = $this->onFarmA(Role::AgriDoctor);
        $case = $this->inTenant(function (): HealthCase {
            $unit = LandUnit::query()->create(['farm_id' => $this->farmA->id, 'type' => 'field', 'name' => 'Field']);

            return app(HealthCases::class)->open($this->farmA, $this->owner, ['target' => 'area', 'land_unit_id' => $unit->id, 'severity' => 'low', 'description' => 'Spots']);
        });
        $this->save($doctor, [Permission::HealthCasesManage->value => ['allowed' => false]]);

        $cases = app(HealthCases::class);
        $this->assertTrue($cases->doctors($this->farmA)->contains('id', $doctor->id));
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(__('messages.doctor_cannot_work_cases'));
        $this->inTenant(fn () => $cases->assign($case, $doctor->id));
    }

    #[Test]
    public function stock_transactions_follow_their_own_permissions(): void
    {
        $clerk = $this->onFarmA(Role::Viewer);
        $this->save($clerk, [Permission::SalesRecord->value => ['allowed' => true]]);

        $this->inTenant(function () use ($clerk): void {
            $gate = Gate::forUser($clerk);
            $this->assertTrue($gate->allows('create', StockMovement::class));
            $this->assertTrue($gate->allows('enter', [StockMovement::class, MovementType::Sale]));
            $this->assertFalse($gate->allows('enter', [StockMovement::class, MovementType::Purchase]));
            $this->assertFalse($gate->allows('enter', [StockMovement::class, null]), 'transfers are adjustments');
            $this->assertFalse($gate->allows('viewPrices', StockMovement::class));
        });
    }

    #[Test]
    public function doctors_and_engineers_see_the_same_workspace_pages_when_their_permissions_match(): void
    {
        $this->subscribe($this->farmA, 'basic', ['agri_doctor', 'agri_engineer']);
        $doctor = $this->onFarmA(Role::AgriDoctor);
        $engineer = $this->onFarmA(Role::AgriEngineer);
        $mango = Crop::query()->where('code', 'mango')->value('id');
        $this->inTenant(fn () => FertilizationPlan::query()->create(['farm_id' => $this->farmA->id, 'crop_id' => $mango, 'name' => 'Plan on A']));
        $doctorBase = "/doctor/{$this->organization->slug}";
        $engineerBase = "/engineer/{$this->organization->slug}";

        foreach (['fertilization-plans', 'irrigation-plans', 'tasks', 'health-cases'] as $page) {
            $this->actingAs($doctor)->get("{$doctorBase}/{$page}")->assertOk();
            $this->actingAs($engineer)->get("{$engineerBase}/{$page}")->assertOk();
        }
        $this->actingAs($doctor)->get("{$doctorBase}/fertilization-plans")->assertSee('Plan on A');

        // The owner takes fertilization plans away from the doctor only.
        $this->save($doctor, [Permission::FertilizationView->value => ['allowed' => false]]);
        $this->actingAs($doctor)->get("{$doctorBase}/fertilization-plans")->assertForbidden();
        $this->actingAs($engineer)->get("{$engineerBase}/fertilization-plans")->assertOk()->assertSee('Plan on A');
    }

    #[Test]
    public function the_owner_changes_permissions_on_the_member_page(): void
    {
        $worker = $this->onFarmA(Role::Worker, ['locale' => 'en']);
        $membership = $this->membership($worker);
        $this->actingAs($this->owner);
        Filament::setCurrentPanel(Filament::getPanel('org'));
        Filament::setTenant($this->organization);
        tenancy()->initialize($this->organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);
        $map = MembershipResource::permissionKey(Permission::MapView);
        $reports = MembershipResource::permissionKey(Permission::ReportsView);

        Livewire::test(EditMembership::class, ['record' => $membership->id])
            ->assertFormSet(["permissions.{$map}.allowed" => true, "permissions.{$reports}.allowed" => false])
            ->fillForm(["permissions.{$map}.allowed" => false, "permissions.{$reports}.allowed" => true])
            ->call('save')->assertHasNoFormErrors();

        $changes = app(Members::class)->permissionChanges($membership);
        $this->assertSame(PermissionEffect::Removed, $changes[Permission::MapView->value]->effect);
        $this->assertSame(PermissionEffect::Added, $changes[Permission::ReportsView->value]->effect);

        Livewire::test(EditMembership::class, ['record' => $membership->id])
            ->callAction('reset_permissions')->assertNotified();
        $this->assertSame([], app(Members::class)->permissionChanges($membership));

        $this->get("/org/{$this->organization->slug}/memberships/{$this->membership($this->owner)->id}/edit")
            ->assertForbidden();
    }
}

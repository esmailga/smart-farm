<?php

namespace Tests\Feature\Tenancy;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\Role;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Equipment\Models\Equipment;
use App\Domains\Equipment\Models\EquipmentType;
use App\Domains\Equipment\Notifications\ServiceDue;
use App\Domains\Professionals\Models\VettedProfessional;
use App\Domains\Tenancy\Models\Membership;
use App\Domains\Tenancy\Models\Organization;
use App\Domains\Tenancy\Services\Members;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Who may open the organization panel is the owner's choice for each member. */
class OrganizationPanelPermissionTest extends TestCase
{
    private Organization $organization;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create(['default_locale' => 'en']);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner);
        $this->farmFor($this->organization);
    }

    private function allow(User $member, bool $allowed): void
    {
        $membership = Membership::query()->where('organization_id', $this->organization->id)->where('user_id', $member->id)->firstOrFail();
        app(Members::class)->savePermissions($membership, [Permission::OrganizationPanelOpen->value => ['allowed' => $allowed]], $this->owner);
    }

    private function assertPanel(User $member, bool $opens): void
    {
        $panel = "/org/{$this->organization->slug}";
        $links = $opens ? 1 : 0;
        $this->actingAs($member)->get('/dashboard')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('organizations', $links)->has('homeNav.organizations', $links)->where('in_organization', true));
        foreach ([$panel, "{$panel}/farms"] as $url) {
            $response = $this->actingAs($member)->get($url);
            $opens ? $response->assertOk() : $response->assertForbidden();
        }
    }

    #[Test]
    public function every_role_opens_it_until_the_owner_switches_it_off(): void
    {
        foreach (Role::cases() as $role) {
            if ($role === Role::Worker) {
                $worker = $this->memberOf($this->organization, $role);
                $this->assertFalse(app(AccessManager::class)->opensPanel($worker, $this->organization));
                $this->actingAs($worker)->get("/org/{$this->organization->slug}")->assertForbidden();

                continue;
            }
            $this->assertPanel($this->memberOf($this->organization, $role), true);
        }
    }

    #[Test]
    public function without_it_the_button_is_hidden_and_the_pages_refuse(): void
    {
        $manager = $this->memberOf($this->organization, Role::FarmManager);
        $supervisor = $this->memberOf($this->organization, Role::Supervisor);
        $this->allow($supervisor, false);

        $this->assertPanel($supervisor, false);
        $this->actingAs($supervisor)->get('/org')->assertRedirect("/org/{$this->organization->slug}");
        $this->assertPanel($manager, true);

        $this->allow($supervisor, true);
        $this->assertPanel($supervisor, true);
    }

    #[Test]
    public function the_owner_always_keeps_it(): void
    {
        $this->expectException(ValidationException::class);
        $this->allow($this->owner, false);
    }

    #[Test]
    public function it_is_set_for_each_organization_on_its_own(): void
    {
        $supervisor = $this->memberOf($this->organization, Role::Supervisor);
        $other = Organization::factory()->create();
        $supervisor->organizations()->attach($other->id, ['membership_type' => 'member', 'status' => 'active']);
        app(AccessManager::class)->assignRole($supervisor, $other, Role::Supervisor);
        $supervisor->forceFill(['current_organization_id' => $this->organization->id])->save();
        $this->allow($supervisor, false);

        $panel = Filament::getPanel('org');
        $this->assertSame([$other->id], $supervisor->fresh()->getTenants($panel)->modelKeys());
        $this->assertSame($other->id, $supervisor->fresh()->getDefaultTenant($panel)?->getKey());
        $this->actingAs($supervisor)->get("/org/{$this->organization->slug}")->assertForbidden();
        $this->actingAs($supervisor)->get("/org/{$other->slug}")->assertOk();
    }

    #[Test]
    public function notifications_link_to_the_panel_only_for_those_who_open_it(): void
    {
        $manager = $this->memberOf($this->organization, Role::FarmManager);
        tenancy()->initialize($this->organization);
        $equipment = Equipment::query()->create([
            'name' => 'Tractor', 'equipment_type_id' => EquipmentType::query()->where('code', 'tractor')->firstOrFail()->id, 'tracks_hours' => true, 'current_hours' => 100,
        ]);
        tenancy()->end();
        $notification = new ServiceDue($equipment->id, 100, 100);

        $this->assertNotEmpty($notification->toDatabase($manager)['actions']);
        $this->assertNotNull($notification->toMail($manager)->actionUrl);

        $this->allow($manager, false);
        $this->assertEmpty($notification->toDatabase($manager)['actions']);
        $this->assertNull($notification->toMail($manager)->actionUrl);
    }

    #[Test]
    public function existing_doctors_from_the_platform_keep_it(): void
    {
        $doctor = $this->memberOf($this->organization, Role::AgriDoctor);
        $professional = VettedProfessional::query()->where('user_id', $doctor->id)->firstOrFail();
        $professional->update(['permissions' => [Permission::FarmsView->value]]);
        $access = fn (): bool => $this->app->make(AccessManager::class)->opensPanel($doctor, $this->organization);
        $this->app->forgetInstance(AccessManager::class);
        $this->assertFalse($access());

        $migration = require database_path('migrations/2026_12_26_100000_add_organization_panel_permission.php');
        $migration->up();

        $this->app->forgetInstance(AccessManager::class);
        $this->assertSame([Permission::FarmsView->value, Permission::OrganizationPanelOpen->value], $professional->fresh()->permissions);
        $this->assertTrue($access());
    }
}

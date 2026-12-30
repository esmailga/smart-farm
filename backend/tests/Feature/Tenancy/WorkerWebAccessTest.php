<?php

namespace Tests\Feature\Tenancy;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\Role;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Plant;
use App\Domains\Tenancy\Models\Membership;
use App\Domains\Tenancy\Models\Organization;
use App\Domains\Tenancy\Services\Members;
use App\Filament\Auth\SignIn;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakePhone;
use Tests\TestCase;

/** Workers use the offline mobile app only and are blocked from web login, panels, and web routes. */
class WorkerWebAccessTest extends TestCase
{
    private Organization $organization;

    private User $owner;

    private Farm $farm;

    private User $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        config(['passkeys.relying_party_id' => 'localhost', 'passkeys.allowed_origins' => ['http://localhost:8000']]);

        $this->organization = Organization::factory()->create(['default_locale' => 'en']);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner);
        $this->farm = $this->farmFor($this->organization, ['name' => 'Main Farm']);
        $this->worker = $this->memberOf($this->organization, Role::Worker, ['email' => 'field-worker@example.test']);
        $this->farm->users()->attach($this->worker->id, ['id' => (string) Str::uuid7()]);
    }

    #[Test]
    #[DataProvider('locales')]
    public function workers_cannot_sign_in_on_the_web_or_panels(string $locale): void
    {
        $this->worker->forceFill(['locale' => $locale])->save();

        $this->post("/login?lang={$locale}", [
            'email' => $this->worker->email,
            'password' => 'password',
        ])->assertSessionHasErrors(['email' => trans('auth.worker_mobile_only', [], $locale)]);
        $this->assertGuest();

        app()->setLocale($locale);
        Filament::setCurrentPanel('org');
        Livewire::test(SignIn::class)
            ->fillForm(['email' => $this->worker->email, 'password' => 'password'])
            ->call('authenticate')
            ->assertHasFormErrors(['email' => trans('auth.worker_mobile_only', [], $locale)]);
        $this->assertGuest();
    }

    #[Test]
    public function workers_cannot_sign_in_with_a_saved_passkey_on_the_web(): void
    {
        // User had a passkey before being assigned solely as a worker.
        $user = User::factory()->create(['email' => 'passkey-worker@example.test']);
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/dashboard');
        $options = $this->getJson('/user/passkeys/options')->assertOk()->json('options');
        $phone = new FakePhone;
        $this->postJson('/user/passkeys', ['name' => 'Phone', 'credential' => $phone->save($options)])->assertOk();
        $this->post('/logout');

        $user->organizations()->attach($this->organization->id, [
            'id' => (string) Str::uuid7(),
            'membership_type' => 'member',
            'status' => 'active',
        ]);
        app(AccessManager::class)->assignRole($user, $this->organization, Role::Worker);
        app(AccessManager::class)->flushChanges();

        $loginOptions = $this->getJson('/passkeys/login/options')->assertOk()->json('options');
        $this->postJson('/passkeys/login', ['credential' => $phone->signIn($loginOptions)])
            ->assertUnprocessable();
        $this->assertGuest();
    }

    #[Test]
    public function workers_are_signed_out_of_existing_web_sessions_and_blocked_from_panels_and_password_resets(): void
    {
        Notification::fake();

        $this->actingAs($this->worker)->get('/dashboard')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->actingAs($this->worker)->get("/farms/{$this->farm->id}/map")
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->actingAs($this->worker)->getJson("/farms/{$this->farm->id}/map/features")
            ->assertForbidden();
        $this->assertGuest();

        $this->actingAs($this->worker)->get("/org/{$this->organization->slug}")
            ->assertForbidden();

        auth()->logout();
        $this->post('/forgot-password', ['email' => $this->worker->email])
            ->assertRedirect(route('password.request'));
        Notification::assertNothingSent();
    }

    #[Test]
    public function workers_cannot_be_granted_organization_panel_access_but_keep_mobile_domain_permissions(): void
    {
        $access = app(AccessManager::class);
        $this->assertFalse($access->opensPanel($this->worker, $this->organization));
        $this->assertFalse($access->can($this->worker, $this->organization, Permission::OrganizationPanelOpen));
        $this->assertTrue($access->canOnFarm($this->worker, $this->farm, Permission::TasksExecute));
        $this->assertTrue($access->canOnFarm($this->worker, $this->farm, Permission::HarvestsRecord));

        $membership = Membership::query()
            ->where('organization_id', $this->organization->id)
            ->where('user_id', $this->worker->id)
            ->firstOrFail();

        app(Members::class)->savePermissions($membership, [
            Permission::OrganizationPanelOpen->value => ['allowed' => true],
        ], $this->owner);

        $this->assertFalse($access->opensPanel($this->worker, $this->organization));
        $this->assertSame([], app(Members::class)->permissionChanges($membership));
    }

    #[Test]
    public function a_multi_org_user_who_is_worker_in_one_org_and_manager_in_another_only_sees_the_manager_org_on_web(): void
    {
        $otherOrg = Organization::factory()->create(['default_locale' => 'en']);
        $otherFarm = $this->farmFor($otherOrg, ['name' => 'Manager Farm']);

        $this->worker->organizations()->attach($otherOrg->id, [
            'id' => (string) Str::uuid7(),
            'membership_type' => 'member',
            'status' => 'active',
        ]);
        app(AccessManager::class)->assignRole($this->worker, $otherOrg, Role::FarmManager);
        app(AccessManager::class)->flushChanges();

        tenancy()->initialize($this->organization);
        $workerOrgPlant = Plant::query()->create([
            'farm_id' => $this->farm->id,
            'tag_code' => 'WRK-001',
        ]);
        tenancy()->end();

        tenancy()->initialize($otherOrg);
        $managerOrgPlant = Plant::query()->create([
            'farm_id' => $otherFarm->id,
            'tag_code' => 'MGR-001',
        ]);
        tenancy()->end();

        // Can sign in on the web because they manage otherOrg.
        $this->post('/login', ['email' => $this->worker->email, 'password' => 'password'])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($this->worker);

        // Dashboard and /farms exclude the worker-only organization and farm.
        $this->get('/dashboard')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('farms', 1)
            ->where('farms.0.id', $otherFarm->id)
            ->has('organizations', 1)
            ->where('organizations.0.id', $otherOrg->id));

        $this->get('/farms')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('organizations', 1)
            ->where('organizations.0.id', $otherOrg->id));

        // Direct web access to the worker-only org's panel, farm, and QR tag is blocked.
        $this->get("/org/{$this->organization->slug}")->assertForbidden();
        $this->get("/farms/{$this->farm->id}/map")->assertForbidden();
        $this->get("/t/{$workerOrgPlant->tag_code}")->assertNotFound();

        // Direct web access to the manager org's panel, farm, and QR tag works normally.
        $this->get("/org/{$otherOrg->slug}")->assertOk();
        $this->get("/farms/{$otherFarm->id}/map")->assertOk();
        $this->get("/t/{$managerOrgPlant->tag_code}")
            ->assertRedirect(route('farms.plants.show', ['farm' => $otherFarm, 'plant' => $managerOrgPlant->id]));
    }
}

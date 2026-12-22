<?php

namespace Tests\Feature\Health;

use App\Domains\Access\Enums\Role;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Services\HealthCases;
use App\Domains\Tenancy\Enums\MembershipType;
use App\Domains\Tenancy\Models\Membership;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Org\Resources\MembershipResource\Pages\EditMembership;
use App\Filament\Org\Resources\MembershipResource\Pages\ListMemberships;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class DoctorPanelTest extends TestCase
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
        $this->subscribe($this->farmA, 'basic', ['agri_doctor']);
        $this->subscribe($this->farmB, 'basic', ['agri_doctor']);
    }

    private function caseOn(Farm $farm, string $description): HealthCase
    {
        tenancy()->initialize(Organization::query()->find($farm->organization_id));
        $unit = LandUnit::query()->create(['farm_id' => $farm->id, 'type' => 'field', 'name' => 'Field']);
        $owner = User::query()->whereHas('organizations', fn ($q) => $q->whereKey($farm->organization_id))->firstOrFail();
        $case = app(HealthCases::class)->open($farm, $owner, ['target' => 'area', 'land_unit_id' => $unit->id, 'severity' => 'low', 'description' => $description]);
        tenancy()->end();

        return $case;
    }

    /** A consultant doctor on some farms of an organization. */
    private function consultant(Organization $organization, array $farms, array $membership = []): User
    {
        $doctor = $this->memberOf($organization, Role::AgriDoctor, ['name' => 'Consultant', 'locale' => 'en'], ['membership_type' => 'consultant', ...$membership]);
        foreach ($farms as $farm) {
            $farm->users()->attach($doctor->id, ['id' => (string) Str::uuid7()]);
        }

        return $doctor;
    }

    #[Test]
    public function a_consultant_doctor_sees_only_the_farms_they_are_given(): void
    {
        $doctor = $this->consultant($this->organization, [$this->farmA], ['expires_at' => now()->addMonth()]);
        $onA = $this->caseOn($this->farmA, 'Spots on A');
        $onB = $this->caseOn($this->farmB, 'Spots on B');
        $base = "/doctor/{$this->organization->slug}";

        $this->actingAs($doctor)->get('/doctor')->assertRedirect($base);
        $this->actingAs($doctor)->get($base)->assertOk()->assertSee(__('app.doctor_stats.cases_to_handle'));
        $this->actingAs($doctor)->get("{$base}/health-cases")->assertOk()->assertSee('Farm A')->assertDontSee('Farm B');
        $this->actingAs($doctor)->get("{$base}/health-cases/{$onA->id}")->assertOk();
        $this->actingAs($doctor)->get("{$base}/health-cases/{$onB->id}")->assertNotFound();
        $this->actingAs($doctor)->get("{$base}/symptom-checker")->assertOk();
        $this->actingAs($doctor)->get("{$base}/health-conditions")->assertOk();
    }

    #[Test]
    public function the_doctor_switches_between_organizations_with_the_add_on(): void
    {
        $doctor = $this->consultant($this->organization, [$this->farmA]);
        $second = Organization::factory()->create(['name' => 'Second org']);
        $this->memberOf($second, Role::OrgOwner);
        $secondFarm = $this->farmFor($second);
        $this->subscribe($secondFarm, 'basic', ['agri_doctor']);
        $doctor->organizations()->attach($second->id, ['id' => (string) Str::uuid7(), 'membership_type' => 'consultant', 'status' => 'active']);
        app(AccessManager::class)->assignRole($doctor, $second, Role::AgriDoctor);
        $secondFarm->users()->attach($doctor->id, ['id' => (string) Str::uuid7()]);

        $third = Organization::factory()->create(['name' => 'No add-on org']);
        $this->memberOf($third, Role::OrgOwner);
        $thirdFarm = $this->farmFor($third);
        $this->subscribe($thirdFarm, 'basic');
        $doctor->organizations()->attach($third->id, ['id' => (string) Str::uuid7(), 'membership_type' => 'consultant', 'status' => 'active']);
        app(AccessManager::class)->assignRole($doctor, $third, Role::AgriDoctor);
        $thirdFarm->users()->attach($doctor->id, ['id' => (string) Str::uuid7()]);
        $this->provide($doctor, $second);
        $this->provide($doctor, $third);

        $this->assertEqualsCanonicalizing([$this->organization->id, $second->id], $doctor->doctorOrganizations()->pluck('id')->all());
        $this->actingAs($doctor)->get("/doctor/{$second->slug}/health-cases")->assertOk();
        $this->actingAs($doctor)->get("/doctor/{$third->slug}/health-cases")->assertNotFound();
        // The organization panel still works there for whatever their role allows.
        $this->actingAs($doctor)->get("/org/{$third->slug}")->assertOk();
    }

    #[Test]
    public function an_expired_consultant_and_non_doctors_cannot_open_the_doctor_panel(): void
    {
        $expired = $this->consultant($this->organization, [$this->farmA], ['expires_at' => now()->subDay()]);
        $this->actingAs($expired)->get('/doctor')->assertForbidden();
        $this->assertFalse(app(AccessManager::class)->canAccessFarm($expired, $this->farmA));

        $worker = $this->memberOf($this->organization, Role::Worker);
        $this->actingAs($worker)->get('/doctor')->assertForbidden();
        $this->actingAs($this->owner)->get('/doctor')->assertForbidden();
    }

    #[Test]
    public function the_owner_adds_a_staff_doctor_who_works_in_the_organization_panel_only(): void
    {
        $this->actingAs($this->owner);
        Filament::setCurrentPanel(Filament::getPanel('org'));
        Filament::setTenant($this->organization);
        tenancy()->initialize($this->organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);

        Livewire::test(ListMemberships::class)->callAction('add', [
            'email' => 'Dr.Huda@Example.test', 'name' => 'Dr Huda', 'role' => Role::AgriDoctor->value,
            'farm_ids' => [$this->farmA->id], 'expires_at' => now()->addMonths(3)->toDateTimeString(),
        ])->assertHasNoActionErrors()->assertNotified();

        $doctor = User::query()->where('email', 'dr.huda@example.test')->firstOrFail();
        $membership = Membership::query()->where('organization_id', $this->organization->id)->where('user_id', $doctor->id)->firstOrFail();
        $this->assertSame(MembershipType::Member, $membership->membership_type);
        $this->assertFalse($membership->isProvided());
        // Only doctors the platform provides open the doctor workspace.
        $this->assertTrue($doctor->doctorOrganizations()->isEmpty());
        $this->assertNotNull($membership->expires_at);
        $this->assertSame([$this->farmA->id], DB::table('farm_user')->where('user_id', $doctor->id)->pluck('farm_id')->all());
        $this->assertTrue(app(AccessManager::class)->inOrganization($this->organization, fn () => $doctor->hasRole(Role::AgriDoctor->value), $doctor));
        $this->assertNotEmpty($doctor->password);
        $this->assertFalse(Hash::check('', $doctor->password));

        Livewire::test(ListMemberships::class)->callAction('add', ['email' => 'dr.huda@example.test', 'role' => 'worker'])
            ->assertNotified(__('messages.member_exists'));

        Livewire::test(EditMembership::class, ['record' => $membership->id])
            ->assertFormSet(['role' => Role::AgriDoctor->value, 'farm_ids' => [$this->farmA->id]])
            ->fillForm(['role' => Role::FarmManager->value])->call('save')->assertHasNoFormErrors();
        $this->assertSame(0, DB::table('farm_user')->where('user_id', $doctor->id)->count(), 'managers see every farm');
        $this->assertTrue(app(AccessManager::class)->inOrganization($this->organization, fn () => $doctor->hasRole(Role::FarmManager->value), $doctor));
    }
}

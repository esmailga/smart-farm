<?php

namespace Tests\Feature\Tenancy;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\PermissionScope;
use App\Domains\Access\Enums\Role;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Models\Farm;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Domains\Professionals\Enums\RequestStatus;
use App\Domains\Professionals\Models\ProfessionalRequest;
use App\Domains\Professionals\Models\VettedProfessional;
use App\Domains\Professionals\Notifications\ProfessionalsNotification;
use App\Domains\Professionals\Services\Professionals;
use App\Domains\Tenancy\Models\Membership;
use App\Domains\Tenancy\Models\Organization;
use App\Domains\Tenancy\Services\Members;
use App\Filament\Admin\Resources\ProfessionalRequestResource\Pages\ListProfessionalRequests as AdminRequests;
use App\Filament\Admin\Resources\VettedProfessionalResource\Pages\CreateVettedProfessional;
use App\Filament\Admin\Resources\VettedProfessionalResource\Pages\EditVettedProfessional;
use App\Filament\Org\Pages\Billing;
use App\Filament\Org\Resources\ProfessionalRequestResource\Pages\ListProfessionalRequests;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Doctors and engineers the platform vets and provides: the platform's permission limit,
 * withdrawing, and organizations requesting one.
 */
class ProvidedProfessionalsTest extends TestCase
{
    private Organization $organization;

    private User $owner;

    private User $manager;

    private User $admin;

    private Farm $withAddOns;

    private Farm $basicOnly;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create(['default_locale' => 'en']);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner, ['locale' => 'en']);
        $this->manager = $this->memberOf($this->organization, Role::FarmManager, ['locale' => 'en']);
        $this->admin = User::factory()->create(['is_platform_admin' => true, 'locale' => 'en']);
        $this->withAddOns = $this->farmFor($this->organization, ['name' => 'Farm with add-ons']);
        $this->basicOnly = $this->farmFor($this->organization, ['name' => 'Basic farm']);
        $this->subscribe($this->withAddOns, 'basic', ['agri_doctor', 'agri_engineer']);
        $this->subscribe($this->basicOnly, 'basic');
    }

    private function vetted(ProfessionalType $type, ?array $limit = null, string $name = 'Dr Huda'): VettedProfessional
    {
        $user = User::factory()->create(['name' => $name, 'locale' => 'en']);

        return app(Professionals::class)->vet($user, $type, $limit === null ? [] : ['permissions' => $limit], $this->admin);
    }

    private function membership(User $user, ?Organization $organization = null): Membership
    {
        return Membership::query()->where('organization_id', ($organization ?? $this->organization)->id)->where('user_id', $user->id)->firstOrFail();
    }

    private function request(ProfessionalType $type = ProfessionalType::Doctor, ?User $by = null): ProfessionalRequest
    {
        return app(Professionals::class)->submit($this->organization, $type, [
            'farm_ids' => [$this->withAddOns->id], 'details' => 'Leaves turning yellow', 'urgency' => 'urgent',
        ], $by ?? $this->manager);
    }

    private function inOrgPanel(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('org'));
        Filament::setTenant($this->organization);
        tenancy()->initialize($this->organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);
    }

    #[Test]
    public function a_request_is_assigned_by_the_admin_and_the_doctor_joins_on_the_requested_farms(): void
    {
        Notification::fake();
        $doctor = $this->vetted(ProfessionalType::Doctor);
        $request = $this->request();

        $this->assertSame(RequestStatus::Open, $request->status);
        Notification::assertSentTo($this->admin, ProfessionalsNotification::class, fn ($n) => $n->event === 'submitted');

        app(Professionals::class)->assign($request, $doctor, $this->admin);

        $membership = $this->membership($doctor->user);
        $this->assertTrue($membership->isProvided());
        $this->assertSame(Role::AgriDoctor, app(Members::class)->role($membership));
        $this->assertSame([$this->withAddOns->id], app(Members::class)->farmIds($membership));
        $this->assertSame(RequestStatus::Assigned, $request->fresh()->status);
        $this->assertSame([$this->organization->id], $doctor->user->fresh()->doctorOrganizations()->pluck('id')->all());
        $this->actingAs($doctor->user->fresh())->get("/doctor/{$this->organization->slug}")->assertOk();
        foreach ([$this->owner, $this->manager, $doctor->user] as $person) {
            Notification::assertSentTo($person, ProfessionalsNotification::class, fn ($n) => $n->event === 'assigned');
        }

        // An engineer can't be given a doctor request.
        Filament::setCurrentPanel(Filament::getPanel('org'));
        $engineer = $this->vetted(ProfessionalType::Engineer, name: 'Eng Ali');
        $this->expectException(ValidationException::class);
        app(Professionals::class)->assign($this->request(), $engineer, $this->admin);
    }

    #[Test]
    public function requests_need_the_permission_and_a_farm_with_the_add_on(): void
    {
        $this->expectExceptionObject(new AuthorizationException);
        try {
            app(Professionals::class)->submit($this->organization, ProfessionalType::Doctor, ['farm_ids' => [$this->basicOnly->id], 'details' => 'x'], $this->manager);
            $this->fail('A farm without the add-on was accepted.');
        } catch (ValidationException) {
        }
        $worker = $this->memberOf($this->organization, Role::Worker);
        $this->request(by: $worker);
    }

    #[Test]
    public function the_platform_limit_caps_what_the_owner_can_give(): void
    {
        $doctor = $this->vetted(ProfessionalType::Doctor, [Permission::HealthCasesView->value, Permission::HealthCasesManage->value, Permission::FarmsView->value, Permission::MapView->value]);
        app(Professionals::class)->assign($this->request(), $doctor, $this->admin);
        $user = $doctor->user->fresh();
        $membership = $this->membership($user);
        $access = app(AccessManager::class);

        // The role gives prescriptions, but the platform doesn't.
        $this->assertTrue($access->roleCan($user, $this->organization, Permission::PrescriptionsSign));
        $this->assertFalse($access->can($user, $this->organization, Permission::PrescriptionsSign));
        $this->assertTrue($access->can($user, $this->organization, Permission::HealthCasesManage));

        // The owner can narrow inside the limit, but not add beyond it.
        app(Members::class)->savePermissions($membership, [Permission::HealthCasesManage->value => ['allowed' => false]], $this->owner);
        $this->assertFalse($access->can($user, $this->organization, Permission::HealthCasesManage));
        try {
            app(Members::class)->savePermissions($membership, [Permission::TasksView->value => ['allowed' => true, 'scope' => PermissionScope::AssignedFarms]], $this->owner);
            $this->fail('A permission beyond the limit was added.');
        } catch (ValidationException) {
        }
        try {
            app(Members::class)->update($membership, ['role' => Role::AgriEngineer->value]);
            $this->fail('The role of a provided member was changed.');
        } catch (ValidationException) {
        }

        // Lowering the limit applies at once, in every organization.
        $second = Organization::factory()->create();
        $this->memberOf($second, Role::OrgOwner);
        $secondFarm = $this->farmFor($second);
        $this->subscribe($secondFarm, 'basic', ['agri_doctor']);
        app(Professionals::class)->provideDirectly($doctor, $second, [$secondFarm->id], $this->admin);
        $this->assertTrue($access->can($user, $second, Permission::MapView));
        app(Professionals::class)->setLimit($doctor, [Permission::HealthCasesView->value, Permission::FarmsView->value]);
        $this->assertFalse($access->can($user, $second, Permission::MapView));
        $this->assertFalse($access->can($user, $this->organization, Permission::MapView));
    }

    #[Test]
    public function withdrawing_removes_access_everywhere_until_reinstated(): void
    {
        Notification::fake();
        $doctor = $this->vetted(ProfessionalType::Doctor);
        app(Professionals::class)->assign($this->request(), $doctor, $this->admin);

        app(Professionals::class)->withdraw($doctor, 'Licence expired', $this->admin);
        $user = $doctor->user->fresh();
        $this->assertFalse($user->canAccessTenant($this->organization));
        $this->actingAs($user)->get('/doctor')->assertForbidden();
        Notification::assertSentTo($this->owner, ProfessionalsNotification::class, fn ($n) => $n->event === 'withdrawn');

        app(Professionals::class)->reinstate($doctor);
        $this->assertTrue($user->fresh()->canAccessTenant($this->organization));
        $this->actingAs($user->fresh())->get("/doctor/{$this->organization->slug}")->assertOk();
    }

    #[Test]
    public function a_replacement_takes_over_and_a_release_ends_their_access(): void
    {
        Notification::fake();
        $first = $this->vetted(ProfessionalType::Engineer, name: 'Eng One');
        $second = $this->vetted(ProfessionalType::Engineer, name: 'Eng Two');
        $request = $this->request(ProfessionalType::Engineer);
        $service = app(Professionals::class);
        $service->assign($request, $first, $this->admin);

        $service->askReplacement($request->fresh(), 'Not available on weekends', $this->owner);
        $this->assertSame(RequestStatus::ReplacementRequested, $request->fresh()->status);
        Notification::assertSentTo($this->admin, ProfessionalsNotification::class, fn ($n) => $n->event === 'replacement_requested');
        $service->assign($request->fresh(), $second, $this->admin);
        $this->assertFalse(Membership::query()->where('user_id', $first->user_id)->exists());
        $this->assertTrue($this->membership($second->user)->isProvided());

        $service->askRelease($request->fresh(), 'Season is over', $this->manager);
        $service->release($request->fresh(), $this->admin);
        $this->assertSame(RequestStatus::Released, $request->fresh()->status);
        $this->assertFalse(Membership::query()->where('user_id', $second->user_id)->exists());
        $this->assertSame(0, DB::table('farm_user')->where('user_id', $second->user_id)->count());
    }

    #[Test]
    public function owners_add_staff_only_and_staff_doctors_stay_out_of_the_workspace(): void
    {
        try {
            app(Members::class)->add($this->organization, ['email' => 'dr@example.test', 'name' => 'Dr', 'role' => 'agri_doctor', 'membership_type' => 'consultant'], $this->owner);
            $this->fail('A consultant was added by email.');
        } catch (ValidationException) {
        }
        $staff = $this->memberOf($this->organization, Role::AgriDoctor, [], ['provided' => false]);
        $this->withAddOns->users()->attach($staff->id, ['id' => (string) Str::uuid7()]);
        $this->assertTrue($staff->doctorOrganizations()->isEmpty());
        $this->actingAs($staff)->get('/doctor')->assertForbidden();
        $this->actingAs($staff)->get("/org/{$this->organization->slug}/health-cases")->assertOk();
    }

    #[Test]
    public function the_buttons_always_show_and_send_people_on_when_no_farm_has_the_add_on(): void
    {
        Notification::fake();
        // Without any add-on farm: the owner goes to the plans, a manager asks the owner.
        DB::table('subscription_addons')->delete();
        app(Entitlements::class)->flush();

        $this->inOrgPanel($this->owner);
        Livewire::test(ListProfessionalRequests::class)
            ->assertActionVisible('request_doctor')->assertActionVisible('request_engineer')
            ->assertActionHasUrl('request_doctor', Billing::getUrl(['need' => 'agri_doctor']).'#plans');

        $this->inOrgPanel($this->manager);
        Livewire::test(ListProfessionalRequests::class)->callAction('request_engineer')->assertNotified(__('messages.owner_asked_for_add_on'));
        Notification::assertSentTo($this->owner, ProfessionalsNotification::class, fn ($n) => $n->event === 'needs_add_on_engineer');
        $this->assertSame(0, ProfessionalRequest::query()->count());

        $this->get("/org/{$this->organization->slug}/billing?need=agri_doctor")->assertForbidden();
        $this->actingAs($this->owner)->get("/org/{$this->organization->slug}/billing?need=agri_doctor")
            ->assertOk()->assertSee(__('billing.plans_heading'));
    }

    #[Test]
    public function members_request_through_the_form_and_the_admin_assigns_in_the_panel(): void
    {
        Notification::fake();
        $doctor = $this->vetted(ProfessionalType::Doctor);
        $this->inOrgPanel($this->manager);
        Livewire::test(ListProfessionalRequests::class)
            ->callAction('request_doctor', ['farm_ids' => [$this->withAddOns->id], 'details' => 'Black spots on mango leaves', 'urgency' => 'urgent'])
            ->assertHasNoActionErrors()->assertNotified(__('messages.request_sent'));
        $request = ProfessionalRequest::query()->sole();
        $this->assertSame([$this->withAddOns->id], $request->farm_ids);
        tenancy()->end();

        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(AdminRequests::class)->assertCanSeeTableRecords([$request])
            ->callTableAction('assign', $request, ['vetted_professional_id' => $doctor->id])->assertHasNoTableActionErrors();
        $this->assertSame(RequestStatus::Assigned, $request->fresh()->status);
        $this->assertTrue($this->membership($doctor->user)->isProvided());

        foreach (['/admin/vetted-professionals', '/admin/vetted-professionals/create', "/admin/vetted-professionals/{$doctor->id}/edit", '/admin/professional-requests'] as $url) {
            $this->get($url)->assertOk();
        }
        $this->actingAs($this->manager)->get("/org/{$this->organization->slug}/professional-requests")->assertOk()->assertSee('Dr Huda');
        $this->actingAs($this->manager)->get("/org/{$this->organization->slug}/farms/{$this->withAddOns->id}/edit")->assertOk()->assertSee(__('actions.request_doctor'));
    }

    #[Test]
    public function the_admin_vets_someone_with_a_limit_and_changes_it(): void
    {
        $user = User::factory()->create(['name' => 'Eng Sara']);
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(CreateVettedProfessional::class)
            ->fillForm(['user_id' => $user->id, 'type' => ProfessionalType::Engineer->value])
            ->assertFormSet(['limit.crop_care' => array_values(array_intersect(
                array_map(fn (Permission $p) => $p->value, Permission::groups()['crop_care']),
                VettedProfessional::defaultPermissions(ProfessionalType::Engineer),
            ))])
            ->call('create')->assertHasNoFormErrors();
        $professional = VettedProfessional::query()->where('user_id', $user->id)->sole();
        $this->assertContains(Permission::FertilizationApprove->value, $professional->permissions);

        Livewire::test(EditVettedProfessional::class, ['record' => $professional->id])
            ->fillForm(['limit.crop_care' => [Permission::IrrigationView->value]])->call('save')->assertHasNoFormErrors();
        $this->assertNotContains(Permission::FertilizationApprove->value, $professional->fresh()->permissions);
        $this->assertContains(Permission::IrrigationView->value, $professional->fresh()->permissions);
    }
}

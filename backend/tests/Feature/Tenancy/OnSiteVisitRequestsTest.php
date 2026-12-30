<?php

namespace Tests\Feature\Tenancy;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\PermissionScope;
use App\Domains\Access\Enums\Role;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Health\Enums\CaseSeverity;
use App\Domains\Health\Services\HealthCases;
use App\Domains\Professionals\Enums\EngineerNeed;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Domains\Professionals\Enums\RequestUrgency;
use App\Domains\Professionals\Enums\VisitRequestStatus;
use App\Domains\Professionals\Enums\VisitTimeSlot;
use App\Domains\Professionals\Models\OnSiteVisitRequest;
use App\Domains\Professionals\Models\VettedProfessional;
use App\Domains\Professionals\Notifications\OnSiteVisitNotification;
use App\Domains\Professionals\Services\OnSiteVisits;
use App\Domains\Professionals\Services\Professionals;
use App\Domains\Tenancy\Models\Membership;
use App\Domains\Tenancy\Models\Organization;
use App\Domains\Tenancy\Services\Members;
use App\Filament\Admin\Resources\OnSiteVisitRequestResource\Pages\ListOnSiteVisitRequests as AdminVisits;
use App\Filament\Org\Resources\OnSiteVisitRequestResource\Pages\ListOnSiteVisitRequests as OrgVisits;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Physical on-site visit requests from platform-provided plant protection engineers and
 * agricultural engineers: organization permission matrix, farm add-on gating, Org/Admin/Doctor
 * panel flows, and web app (farm map & health cases) request flow.
 */
class OnSiteVisitRequestsTest extends TestCase
{
    private Organization $organization;

    private User $owner;

    private User $manager;

    private User $supervisor;

    private User $admin;

    private Farm $farmWithAddOns;

    private Farm $otherFarmWithAddOns;

    private Farm $basicFarm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create(['default_locale' => 'en']);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner, ['locale' => 'en']);
        $this->manager = $this->memberOf($this->organization, Role::FarmManager, ['locale' => 'en']);
        $this->supervisor = $this->memberOf($this->organization, Role::Supervisor, ['locale' => 'en']);
        $this->admin = User::factory()->platformAdmin()->create(['locale' => 'en']);

        $this->farmWithAddOns = $this->farmFor($this->organization, ['name' => 'Al-Wadi Farm']);
        $this->otherFarmWithAddOns = $this->farmFor($this->organization, ['name' => 'Al-Jabal Farm']);
        $this->basicFarm = $this->farmFor($this->organization, ['name' => 'Basic Farm']);

        $this->subscribe($this->farmWithAddOns, 'basic', ['agri_doctor', 'agri_engineer']);
        $this->subscribe($this->otherFarmWithAddOns, 'basic', ['agri_doctor', 'agri_engineer']);
        $this->subscribe($this->basicFarm, 'basic');

        // Assign the supervisor only to Al-Wadi Farm.
        $this->farmWithAddOns->users()->attach($this->supervisor->id, ['id' => (string) Str::uuid7()]);
    }

    /** @return array<string, array{0: string}> */
    public static function locales(): array
    {
        return ['Arabic' => ['ar'], 'English' => ['en']];
    }

    private function vetted(ProfessionalType $type, string $name): VettedProfessional
    {
        $user = User::factory()->create(['name' => $name, 'locale' => 'en']);

        return app(Professionals::class)->vet($user, $type, [], $this->admin);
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
    public function organization_permission_matrix_controls_who_can_request_on_site_visits(): void
    {
        Notification::fake();

        // Both visit permissions are part of the "professionals" group in the org permission matrix and farm-scoped.
        $this->assertContains(Permission::RequestDoctorVisit, Permission::groups()['professionals']);
        $this->assertContains(Permission::RequestEngineerVisit, Permission::groups()['professionals']);
        $this->assertTrue(Permission::RequestDoctorVisit->isFarmScoped());
        $this->assertTrue(Permission::RequestEngineerVisit->isFarmScoped());

        // Supervisor does NOT have visit request permission by default.
        try {
            app(OnSiteVisits::class)->submit($this->organization, $this->farmWithAddOns, ProfessionalType::Doctor, [
                'preferred_date' => now()->addDays(2)->toDateString(),
                'details' => 'Need inspection',
            ], $this->supervisor);
            $this->fail('Expected AuthorizationException');
        } catch (AuthorizationException) {
            // expected
        }

        // Web cases page hides visit_request for supervisor before permission is granted.
        $this->actingAs($this->supervisor)->get("/farms/{$this->farmWithAddOns->id}/cases")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('visit_request', null));

        // OrgOwner grants RequestDoctorVisit on AssignedFarms via the permission matrix.
        $membership = Membership::query()
            ->where('organization_id', $this->organization->id)
            ->where('user_id', $this->supervisor->id)
            ->firstOrFail();
        app(Members::class)->savePermissions($membership, [
            Permission::RequestDoctorVisit->value => ['allowed' => true, 'scope' => PermissionScope::AssignedFarms->value],
        ], $this->owner);

        // Now the supervisor sees visit_request on their assigned farm (doctor only) and can submit via web endpoint.
        $this->actingAs($this->supervisor)->get("/farms/{$this->farmWithAddOns->id}/cases")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('visit_request.can_doctor', true)
                ->where('visit_request.can_engineer', false));

        $this->actingAs($this->supervisor)->postJson("/farms/{$this->farmWithAddOns->id}/on-site-visits", [
            'type' => ProfessionalType::Doctor->value,
            'preferred_date' => now()->addDays(3)->toDateString(),
            'preferred_time' => VisitTimeSlot::Morning->value,
            'urgency' => RequestUrgency::Urgent->value,
            'details' => 'Yellow spots spreading in Block A',
            'contact_phone' => '+967770001122',
        ])->assertCreated();

        $this->assertDatabaseHas('on_site_visit_requests', [
            'organization_id' => $this->organization->id,
            'farm_id' => $this->farmWithAddOns->id,
            'type' => ProfessionalType::Doctor->value,
            'status' => VisitRequestStatus::Open->value,
            'requested_by' => $this->supervisor->id,
        ]);

        // Still forbidden for an engineer visit or on an unassigned farm.
        $this->actingAs($this->supervisor)->postJson("/farms/{$this->farmWithAddOns->id}/on-site-visits", [
            'type' => ProfessionalType::Engineer->value,
            'preferred_date' => now()->addDays(3)->toDateString(),
            'preferred_time' => VisitTimeSlot::Afternoon->value,
            'urgency' => RequestUrgency::Normal->value,
            'details' => 'Check drip lines',
        ])->assertForbidden();

        try {
            app(OnSiteVisits::class)->submit($this->organization, $this->otherFarmWithAddOns, ProfessionalType::Doctor, [
                'preferred_date' => now()->addDays(2)->toDateString(),
                'details' => 'Unassigned farm visit',
            ], $this->supervisor);
            $this->fail('Expected AuthorizationException for unassigned farm');
        } catch (AuthorizationException) {
            // expected
        }
    }

    #[Test]
    public function farm_without_matching_addon_cannot_request_on_site_visit(): void
    {
        Notification::fake();

        try {
            app(OnSiteVisits::class)->submit($this->organization, $this->basicFarm, ProfessionalType::Doctor, [
                'preferred_date' => now()->addDays(2)->toDateString(),
                'details' => 'Check trees',
            ], $this->manager);
            $this->fail('Expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('farm_id', $e->errors());
        }
    }

    #[Test]
    public function full_on_site_visit_lifecycle_from_org_to_admin_to_vetted_professional(): void
    {
        Notification::fake();
        $doctor = $this->vetted(ProfessionalType::Doctor, 'Dr Salma');
        $engineer = $this->vetted(ProfessionalType::Engineer, 'Eng Tariq');

        // Provide the doctor to the organization so they can also open /doctor/{slug}/on-site-visits.
        app(Professionals::class)->provideDirectly($doctor, $this->organization, [$this->farmWithAddOns->id], $this->admin);

        tenancy()->initialize($this->organization);
        $block = LandUnit::query()->create(['farm_id' => $this->farmWithAddOns->id, 'type' => 'block', 'name' => 'Block 1']);
        $case = app(HealthCases::class)->open($this->farmWithAddOns, $this->manager, [
            'target' => 'area',
            'land_unit_id' => $block->id,
            'severity' => CaseSeverity::Moderate->value,
            'description' => 'Leaf blight in Block 1',
        ]);
        tenancy()->end();

        // 1. Manager submits doctor on-site visit via Org panel Livewire action.
        $this->inOrgPanel($this->manager);
        Livewire::test(OrgVisits::class)
            ->callAction('request_doctor_visit', [
                'farm_id' => $this->farmWithAddOns->id,
                'land_unit_id' => $block->id,
                'health_case_id' => $case->id,
                'preferred_date' => now()->addDays(2)->toDateString(),
                'preferred_time' => VisitTimeSlot::Morning->value,
                'urgency' => RequestUrgency::Urgent->value,
                'preferred_professional_id' => $doctor->id,
                'contact_name' => 'Farm Manager',
                'contact_phone' => '+967771234567',
                'details' => 'Please inspect blight in Block 1',
            ])
            ->assertNotified();
        tenancy()->end();

        $visit = OnSiteVisitRequest::query()->withoutGlobalScopes()->firstOrFail();
        $this->assertSame(VisitRequestStatus::Open, $visit->status);
        $this->assertSame($case->id, $visit->health_case_id);
        $this->assertSame($doctor->id, $visit->preferred_professional_id);
        Notification::assertSentTo($this->admin, OnSiteVisitNotification::class, fn ($n) => $n->event === 'submitted');

        // 2. Wrong professional type cannot be scheduled.
        try {
            app(OnSiteVisits::class)->schedule($visit, $engineer, now()->addDays(2)->setTime(9, 0), null, $this->admin);
            $this->fail('Expected ValidationException for wrong specialist type');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('vetted_professional_id', $e->errors());
        }

        // 3. Platform Admin schedules the visit via Admin panel Livewire action.
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(AdminVisits::class)
            ->callTableAction('schedule', $visit, [
                'vetted_professional_id' => $doctor->id,
                'scheduled_for' => now()->addDays(2)->setTime(9, 30)->format('Y-m-d H:i'),
                'platform_note' => 'Dr Salma will arrive at 9:30 AM',
            ])
            ->assertNotified();

        $visit->refresh();
        $this->assertSame(VisitRequestStatus::Scheduled, $visit->status);
        $this->assertSame($doctor->id, $visit->vetted_professional_id);
        foreach ([$this->owner, $this->manager, $doctor->user] as $person) {
            Notification::assertSentTo($person, OnSiteVisitNotification::class, fn ($n) => $n->event === 'scheduled');
        }

        // 4. Assigned vetted doctor sees the visit in /doctor/{org}/on-site-visits and completes it.
        $this->actingAs($doctor->user->fresh())
            ->get("/doctor/{$this->organization->slug}/on-site-visits")
            ->assertOk()
            ->assertSee('Al-Wadi Farm');

        app(OnSiteVisits::class)->complete($visit, 'Inspected Block 1; confirmed fungal blight and advised copper spray.', $doctor->user);
        $visit->refresh();
        $this->assertSame(VisitRequestStatus::Completed, $visit->status);
        $this->assertNotNull($visit->completed_at);
        $this->assertSame($doctor->user->id, $visit->completed_by);
        Notification::assertSentTo($this->manager, OnSiteVisitNotification::class, fn ($n) => $n->event === 'completed');

        // 5. Engineer visit submitted via web endpoint and then cancelled by manager.
        tenancy()->end();
        Filament::setCurrentPanel(null);
        $this->flushSession();
        $resp = $this->actingAs($this->manager->fresh())->postJson("/farms/{$this->farmWithAddOns->id}/on-site-visits", [
            'type' => ProfessionalType::Engineer->value,
            'preferred_date' => now()->addDays(4)->toDateString(),
            'preferred_time' => VisitTimeSlot::Afternoon->value,
            'urgency' => RequestUrgency::Normal->value,
            'needs' => [EngineerNeed::Irrigation->value],
            'details' => 'Calibrate drip irrigation pressure',
        ])->assertCreated();

        $engVisit = OnSiteVisitRequest::query()->withoutGlobalScopes()->findOrFail($resp->json('id'));
        app(OnSiteVisits::class)->cancel($engVisit, 'Issue resolved locally', $this->manager);
        $this->assertSame(VisitRequestStatus::Cancelled, $engVisit->fresh()->status);
        Notification::assertSentTo($this->admin, OnSiteVisitNotification::class, fn ($n) => $n->event === 'cancelled');
    }

    #[Test]
    #[DataProvider('locales')]
    public function visit_request_buttons_and_pages_render_cleanly_in_both_locales(string $locale): void
    {
        $this->owner->update(['locale' => $locale]);
        $this->admin->update(['locale' => $locale]);

        tenancy()->initialize($this->organization);
        $block = LandUnit::query()->create(['farm_id' => $this->farmWithAddOns->id, 'type' => 'block', 'name' => 'Block A']);
        $case = app(HealthCases::class)->open($this->farmWithAddOns, $this->owner, [
            'target' => 'area',
            'land_unit_id' => $block->id,
            'severity' => CaseSeverity::Moderate->value,
            'description' => 'Spots on leaves',
        ]);
        tenancy()->end();

        $slug = $this->organization->slug;
        $orgUrls = [
            "/org/{$slug}",
            "/org/{$slug}/on-site-visits",
            "/org/{$slug}/professional-requests",
            "/org/{$slug}/farms/{$this->farmWithAddOns->id}/edit",
            "/org/{$slug}/health-cases",
            "/org/{$slug}/health-cases/{$case->id}",
            "/org/{$slug}/fertilization-plans",
            "/org/{$slug}/irrigation-plans",
            "/org/{$slug}/lab-tests",
            "/org/{$slug}/equipment",
        ];

        foreach ($orgUrls as $url) {
            $response = $this->actingAs($this->owner)->get($url);
            $response->assertOk();
            $visible = strip_tags($response->getContent());
            $this->assertDoesNotMatchRegularExpression(
                '/\b(?:actions|fields|messages|enums|resources)\.[a-z0-9_.]+\b/',
                $visible,
                "Raw translation key leaked on {$url} ({$locale})"
            );
        }

        // Verify the Admin on-site visits page renders cleanly too.
        $adminResponse = $this->actingAs($this->admin)->get('/admin/on-site-visits');
        $adminResponse->assertOk();
        $this->assertDoesNotMatchRegularExpression(
            '/\b(?:actions|fields|messages|enums|resources)\.[a-z0-9_.]+\b/',
            strip_tags($adminResponse->getContent())
        );

        // Verify Web pages (Cases Index, Case Show, Farm Map) receive visit_request props cleanly.
        $this->actingAs($this->owner)->get("/farms/{$this->farmWithAddOns->id}/cases/{$case->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('visit_request.can_doctor', true)
                ->where('visit_request.health_case_id', $case->id));

        $this->actingAs($this->owner)->get("/farms/{$this->farmWithAddOns->id}/map")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('visit_request.can_doctor', true)
                ->where('visit_request.can_engineer', true));
    }
}

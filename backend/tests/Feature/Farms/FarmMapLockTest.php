<?php

namespace Tests\Feature\Farms;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\PermissionScope;
use App\Domains\Access\Enums\Role;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Services\GeoJson;
use App\Domains\Tenancy\Models\Membership;
use App\Domains\Tenancy\Models\Organization;
use App\Domains\Tenancy\Services\Members;
use App\Filament\Org\Resources\FarmResource\Pages\CreateFarm;
use App\Filament\Org\Resources\FarmResource\Pages\EditFarm;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class FarmMapLockTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create();
        $this->farm = $this->farmFor($this->organization);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner);
    }

    private function enterOrgPanel(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('org'));
        Filament::setTenant($this->organization);
        tenancy()->initialize($this->organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);
    }

    #[Test]
    public function creating_a_farm_shows_the_satellite_map_picker_and_saves_locked_coordinates(): void
    {
        $this->enterOrgPanel($this->owner);

        Livewire::test(CreateFarm::class)
            ->assertOk()
            ->assertSee('data-farm-location-map', false)
            ->fillForm([
                'name' => 'مزرعة جبل صبر',
                'code' => 'SB-1',
                'timezone' => 'Asia/Aden',
                'governorate' => 'Taiz',
                'district' => 'Sabr',
                'address' => 'جبل صبر',
                'latitude' => 13.551234,
                'longitude' => 44.018765,
                'map_zoom' => 18,
                'map_locked' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $created = Farm::query()->where('code', 'SB-1')->firstOrFail();
        $this->assertTrue($created->map_locked);
        $this->assertSame(18, $created->map_zoom);
        $this->assertNotNull($created->location);
        $this->assertEqualsWithDelta(13.551234, $created->location->getLatitude(), 0.00001);
        $this->assertEqualsWithDelta(44.018765, $created->location->getLongitude(), 0.00001);
    }

    #[Test]
    public function creating_a_locked_farm_without_coordinates_is_rejected(): void
    {
        $this->enterOrgPanel($this->owner);

        Livewire::test(CreateFarm::class)
            ->fillForm([
                'name' => 'Empty Locked Farm',
                'code' => 'EL-1',
                'timezone' => 'Asia/Aden',
                'map_locked' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['map_locked']);
    }

    #[Test]
    public function editing_a_farm_hydrates_coordinates_and_protects_them_while_locked(): void
    {
        $this->farm->forceFill([
            'location' => app(GeoJson::class)->point(44.205, 15.355),
            'map_zoom' => 17,
            'map_locked' => true,
        ])->save();

        $this->enterOrgPanel($this->owner);

        // Staying locked preserves the original coordinates even if tampered in the form payload.
        Livewire::test(EditFarm::class, ['record' => $this->farm->id])
            ->assertOk()
            ->assertSee('data-farm-location-map', false)
            ->assertFormSet([
                'latitude' => 15.355,
                'longitude' => 44.205,
                'map_zoom' => 17,
                'map_locked' => true,
            ])
            ->set('data.latitude', 14.0)
            ->set('data.longitude', 45.0)
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $this->farm->fresh();
        $this->assertTrue($fresh->map_locked);
        $this->assertEqualsWithDelta(15.355, $fresh->location->getLatitude(), 0.00001);
        $this->assertEqualsWithDelta(44.205, $fresh->location->getLongitude(), 0.00001);

        // Unlocking lets the authorized user move the coordinates.
        Livewire::test(EditFarm::class, ['record' => $this->farm->id])
            ->fillForm([
                'map_locked' => false,
                'latitude' => 15.401234,
                'longitude' => 44.219876,
                'map_zoom' => 16,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $moved = $this->farm->fresh();
        $this->assertFalse($moved->map_locked);
        $this->assertSame(16, $moved->map_zoom);
        $this->assertEqualsWithDelta(15.401234, $moved->location->getLatitude(), 0.00001);
        $this->assertEqualsWithDelta(44.219876, $moved->location->getLongitude(), 0.00001);
    }

    #[Test]
    public function map_page_passes_fixed_initial_view_and_lock_bounds_when_locked(): void
    {
        $this->farm->forceFill([
            'location' => app(GeoJson::class)->point(44.205, 15.355),
            'map_zoom' => 17,
            'map_locked' => true,
        ])->save();

        $this->actingAs($this->owner)->get("/farms/{$this->farm->id}/map")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Farms/Map')
                ->where('farm.map_locked', true)
                ->where('farm.map_zoom', 17)
                ->where('farm.location.latitude', 15.355)
                ->where('farm.location.longitude', 44.205)
                ->where('map.initial_view.zoom', 17)
                ->where('can.lock_map', true)
                ->has('map.lock_bounds', 4)
                ->where('map.lock_min_zoom', fn ($z) => is_int($z) && $z >= 6 && $z <= 17));
    }

    #[Test]
    public function only_users_who_can_create_farms_in_the_permission_matrix_can_lock_or_unlock_the_map(): void
    {
        $this->farm->forceFill([
            'location' => app(GeoJson::class)->point(44.205, 15.355),
            'map_zoom' => 17,
        ])->save();

        // Farm manager has farms.manage by default -> allowed.
        $manager = $this->memberOf($this->organization, Role::FarmManager);
        $this->actingAs($manager)->putJson("/farms/{$this->farm->id}/map-lock", ['map_locked' => true])
            ->assertOk()
            ->assertJsonPath('map_locked', true)
            ->assertJsonCount(4, 'lock_bounds');

        // Supervisor cannot create farms -> forbidden, and can.lock_map is false on the map page.
        $supervisor = $this->memberOf($this->organization, Role::Supervisor);
        $this->farm->users()->attach($supervisor->id, ['id' => (string) Str::uuid7()]);
        $this->actingAs($supervisor)->get("/farms/{$this->farm->id}/map")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can.lock_map', false));
        $this->actingAs($supervisor)->putJson("/farms/{$this->farm->id}/map-lock", ['map_locked' => false])
            ->assertForbidden();

        // Revoking farms.manage from a farm manager removes map-lock access.
        $managerMembership = Membership::query()->where('organization_id', $this->organization->id)->where('user_id', $manager->id)->firstOrFail();
        app(Members::class)->savePermissions($managerMembership, [
            Permission::FarmsManage->value => ['allowed' => false],
        ], $this->owner);
        $this->actingAs($manager)->putJson("/farms/{$this->farm->id}/map-lock", ['map_locked' => false])
            ->assertForbidden();

        // Granting farms.manage to the supervisor allows them to lock/unlock the farm map.
        $supervisorMembership = Membership::query()->where('organization_id', $this->organization->id)->where('user_id', $supervisor->id)->firstOrFail();
        app(Members::class)->savePermissions($supervisorMembership, [
            Permission::FarmsManage->value => ['allowed' => true, 'scope' => PermissionScope::AllFarms->value],
        ], $this->owner);
        $this->actingAs($supervisor)->putJson("/farms/{$this->farm->id}/map-lock", ['map_locked' => false])
            ->assertOk()
            ->assertJsonPath('map_locked', false)
            ->assertJsonPath('lock_bounds', null);
    }

    #[Test]
    public function locking_from_the_map_can_anchor_current_coordinates_and_blocks_outline_changes(): void
    {
        // Without coordinates or outline, locking without viewport coordinates fails cleanly.
        $this->actingAs($this->owner)->putJson("/farms/{$this->farm->id}/map-lock", ['map_locked' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('map_locked');

        // Locking with current viewport coordinates anchors the farm and locks the map.
        $this->actingAs($this->owner)->putJson("/farms/{$this->farm->id}/map-lock", [
            'map_locked' => true,
            'latitude' => 15.361234,
            'longitude' => 44.198765,
            'map_zoom' => 17,
        ])->assertOk()
            ->assertJsonPath('map_locked', true)
            ->assertJsonPath('location.latitude', 15.361234)
            ->assertJsonPath('location.longitude', 44.198765);

        // Outline edits are blocked while the map is locked.
        $square = ['type' => 'Polygon', 'coordinates' => [[[44.2, 15.35], [44.202, 15.35], [44.202, 15.352], [44.2, 15.352], [44.2, 15.35]]]];
        $this->actingAs($this->owner)->putJson("/farms/{$this->farm->id}/outline", ['geometry' => $square])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('geometry');

        // Once unlocked, outline edits succeed again.
        $this->actingAs($this->owner)->putJson("/farms/{$this->farm->id}/map-lock", ['map_locked' => false])->assertOk();
        $this->actingAs($this->owner)->putJson("/farms/{$this->farm->id}/outline", ['geometry' => $square])->assertOk();
    }

    #[Test]
    public function address_geocoding_is_restricted_to_farm_creators_and_returns_parsed_results(): void
    {
        Http::fake([
            'nominatim.openstreetmap.org/*' => Http::response([
                [
                    'display_name' => 'صنعاء، اليمن',
                    'lat' => '15.354722',
                    'lon' => '44.206667',
                    'boundingbox' => ['15.25', '15.45', '44.10', '44.30'],
                ],
            ]),
        ]);

        $this->actingAs($this->owner)->getJson('/geocode?q='.urlencode('صنعاء'))
            ->assertOk()
            ->assertJsonPath('results.0.label', 'صنعاء، اليمن')
            ->assertJsonPath('results.0.latitude', 15.354722)
            ->assertJsonPath('results.0.longitude', 44.206667)
            ->assertJsonCount(4, 'results.0.bounds');

        $worker = $this->memberOf($this->organization, Role::Worker);
        $this->actingAs($worker)->getJson('/geocode?q='.urlencode('صنعاء'))
            ->assertForbidden();
    }
}

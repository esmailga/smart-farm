<?php

namespace Tests\Feature\Farms;

use App\Domains\Access\Enums\Role;
use App\Domains\Billing\Models\Feature;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Services\GeoJson;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MapApiTest extends TestCase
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

    /** About 100 m x 60 m near Sana'a. */
    public static function square(float $lon = 44.2, float $lat = 15.35, float $dLon = 0.00093, float $dLat = 0.00054): array
    {
        return ['type' => 'Polygon', 'coordinates' => [[
            [$lon, $lat], [$lon + $dLon, $lat], [$lon + $dLon, $lat + $dLat], [$lon, $lat + $dLat], [$lon, $lat],
        ]]];
    }

    private function url(string $path = ''): string
    {
        return "/farms/{$this->farm->id}{$path}";
    }

    #[Test]
    public function an_owner_draws_a_field_and_its_area_is_measured(): void
    {
        $response = $this->actingAs($this->owner)->postJson($this->url('/land-units'), [
            'type' => 'field', 'name' => 'الحقل الشمالي', 'code' => 'F1', 'geometry' => self::square(),
        ])->assertCreated();

        $area = $response->json('land_unit.area_m2');
        $this->assertEqualsWithDelta(100 * 60, $area, 300); // ~6,000 m²
        $this->assertSame('field', $response->json('land_unit.type'));
    }

    #[Test]
    public function a_row_drawn_as_a_line_gets_a_length(): void
    {
        $response = $this->actingAs($this->owner)->postJson($this->url('/land-units'), [
            'type' => 'row', 'name' => 'Row 1',
            'geometry' => ['type' => 'LineString', 'coordinates' => [[44.2, 15.35], [44.2009, 15.35]]],
        ])->assertCreated();

        $this->assertEqualsWithDelta(96.6, $response->json('land_unit.length_m'), 1.5);
        $this->assertNull($response->json('land_unit.area_m2'));
    }

    #[Test]
    #[DataProvider('locales')]
    public function a_crossing_polygon_is_rejected_with_a_translated_message(string $locale): void
    {
        app()->setLocale($locale);
        $bowtie = ['type' => 'Polygon', 'coordinates' => [[[44.2, 15.35], [44.201, 15.351], [44.201, 15.35], [44.2, 15.351], [44.2, 15.35]]]];

        $this->actingAs($this->owner)->withSession(['locale' => $locale])
            ->postJson($this->url('/land-units').'?lang='.$locale, ['type' => 'block', 'name' => 'x', 'geometry' => $bowtie])
            ->assertUnprocessable()
            ->assertJsonPath('errors.geometry.0', trans('messages.geometry_self_intersects', [], $locale));
    }

    #[Test]
    public function the_hierarchy_cannot_loop_or_cross_farms(): void
    {
        $field = LandUnit::query()->create(['organization_id' => $this->organization->id, 'farm_id' => $this->farm->id, 'type' => 'field', 'name' => 'F']);
        $block = LandUnit::query()->create(['organization_id' => $this->organization->id, 'farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'B', 'parent_id' => $field->id]);
        $otherFarm = $this->farmFor($this->organization);
        $foreign = LandUnit::query()->create(['organization_id' => $this->organization->id, 'farm_id' => $otherFarm->id, 'type' => 'field', 'name' => 'X']);

        $this->actingAs($this->owner)
            ->patchJson($this->url("/land-units/{$field->id}"), ['parent_id' => $block->id])
            ->assertUnprocessable()->assertJsonValidationErrors('parent_id');

        $this->actingAs($this->owner)
            ->postJson($this->url('/land-units'), ['type' => 'block', 'name' => 'C', 'parent_id' => $foreign->id])
            ->assertUnprocessable()->assertJsonValidationErrors('parent_id');
    }

    #[Test]
    public function deleting_an_area_moves_children_and_plants_up(): void
    {
        $field = LandUnit::query()->create(['organization_id' => $this->organization->id, 'farm_id' => $this->farm->id, 'type' => 'field', 'name' => 'F']);
        $block = LandUnit::query()->create(['organization_id' => $this->organization->id, 'farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'B', 'parent_id' => $field->id]);
        $row = LandUnit::query()->create(['organization_id' => $this->organization->id, 'farm_id' => $this->farm->id, 'type' => 'row', 'name' => 'R', 'parent_id' => $block->id]);
        $plant = Plant::query()->create(['organization_id' => $this->organization->id, 'farm_id' => $this->farm->id, 'land_unit_id' => $block->id]);

        $this->actingAs($this->owner)->deleteJson($this->url("/land-units/{$block->id}"))->assertOk();

        $this->assertSame($field->id, $row->fresh()->parent_id);
        $this->assertSame($field->id, $plant->fresh()->land_unit_id);
    }

    #[Test]
    public function a_plant_placed_on_the_map_joins_the_smallest_area_around_it(): void
    {
        $field = LandUnit::query()->create(['organization_id' => $this->organization->id, 'farm_id' => $this->farm->id, 'type' => 'field', 'name' => 'F',
            'geometry' => app(GeoJson::class)->toGeometry(self::square(44.2, 15.35, 0.01, 0.01), ['Polygon'])]);
        $block = LandUnit::query()->create(['organization_id' => $this->organization->id, 'farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'B', 'parent_id' => $field->id,
            'geometry' => app(GeoJson::class)->toGeometry(self::square(44.201, 15.351, 0.001, 0.001), ['Polygon'])]);

        $response = $this->actingAs($this->owner)->postJson($this->url('/plants'), [
            'longitude' => 44.2015, 'latitude' => 15.3515,
        ])->assertCreated();

        $this->assertSame($block->id, $response->json('plant.land_unit_id'));
        $this->assertMatchesRegularExpression('/^P[34679ACDEFGHJKMNPQRTWXY]{3}-[34679ACDEFGHJKMNPQRTWXY]{4}$/', $response->json('plant.tag_code'));
        $this->assertSame(['F', 'B'], array_column($response->json('plant.land_unit_path'), 'name'));
    }

    #[Test]
    public function tag_codes_are_unique_in_the_organization(): void
    {
        Plant::query()->create(['organization_id' => $this->organization->id, 'farm_id' => $this->farm->id, 'tag_code' => 'A-1']);

        $this->actingAs($this->owner)
            ->postJson($this->url('/plants'), ['longitude' => 44.2, 'latitude' => 15.35, 'tag_code' => ' a-1 '])
            ->assertUnprocessable()->assertJsonValidationErrors('tag_code');
    }

    #[Test]
    public function the_grid_generator_fills_an_area_and_creates_rows(): void
    {
        $block = $this->actingAs($this->owner)->postJson($this->url('/land-units'), [
            'type' => 'block', 'name' => 'Block A', 'geometry' => self::square(),
        ])->json('land_unit');

        $preview = $this->postJson($this->url('/plants/grid'), [
            'land_unit_id' => $block['id'], 'row_spacing' => 6, 'plant_spacing' => 5, 'margin' => 2,
        ])->assertOk();

        // ~ (100-4)/5+1 = 20 plants per row, (60-4)/6+1 = 10 rows
        $this->assertEqualsWithDelta(200, $preview->json('count'), 25);
        $this->assertSame(0, Plant::query()->withoutGlobalScopes()->count());

        $commit = $this->postJson($this->url('/plants/grid'), [
            'land_unit_id' => $block['id'], 'row_spacing' => 6, 'plant_spacing' => 5, 'margin' => 2,
            'create_rows' => true, 'commit' => true, 'planted_at' => '2026-01-01',
        ])->assertCreated();

        $this->assertSame($preview->json('count'), $commit->json('count'));
        $plants = Plant::query()->withoutGlobalScopes()->get();
        $this->assertCount($preview->json('count'), $plants);
        $this->assertCount($plants->pluck('tag_code')->unique()->count(), $plants);
        $rows = LandUnit::query()->withoutGlobalScopes()->where('type', 'row')->get();
        $this->assertCount($preview->json('rows'), $rows);
        $this->assertTrue($rows->every(fn ($r) => $r->parent_id === $block['id']));
        $this->assertTrue($plants->every(fn ($p) => $p->sync_version > 0 && $p->planted_at->toDateString() === '2026-01-01'));
        $this->assertTrue($plants->every(fn ($p) => $rows->firstWhere('id', $p->land_unit_id)?->name === trans('messages.row_name', ['number' => $p->row_no])));

        // One activity entry for the whole batch.
        $this->assertDatabaseHas('activity_log', ['event' => 'plants_placed', 'subject_id' => $this->farm->id]);
    }

    #[Test]
    public function a_triangular_grid_shifts_every_other_row(): void
    {
        $this->actingAs($this->owner);
        $points = $this->postJson($this->url('/plants/grid'), [
            'geometry' => self::square(), 'row_spacing' => 6, 'plant_spacing' => 6, 'pattern' => 'triangular', 'bearing' => 90,
        ])->assertOk()->json('points');

        $this->assertNotEmpty($points);
    }

    #[Test]
    public function the_plant_limit_applies_only_when_the_package_sets_one(): void
    {
        $this->actingAs($this->owner);
        $grid = ['geometry' => self::square(), 'row_spacing' => 5, 'plant_spacing' => 5, 'commit' => true];

        // No subscription: no cap.
        $this->postJson($this->url('/plants/grid'), $grid)->assertCreated();

        // A package that sets max plants = 10 (Basic lists the limit, unlimited until set).
        $subscription = $this->subscribe($this->farm);
        $feature = Feature::query()->where('code', 'limits.max_plants')->firstOrFail();
        $subscription->package->featureValues()->updateOrCreate(['feature_id' => $feature->id], ['enabled' => true, 'limit_value' => 10]);
        app(Entitlements::class)->flush();

        $this->postJson($this->url('/plants'), ['longitude' => 44.2, 'latitude' => 15.35])
            ->assertUnprocessable()->assertJsonValidationErrors('longitude');
    }

    #[Test]
    public function plants_are_imported_from_csv_with_arabic_headers_and_digits(): void
    {
        $csv = "\xEF\xBB\xBFخط العرض,خط الطول,الرمز,الصف,الحالة,تاريخ الزراعة\n"
            ."١٥٫٣٥,٤٤٫٢,T-1,1,سليمة,2026-01-01\n"
            ."15.3501,44.2001,T-2,1,healthy,\n"
            ."99,44.2,T-3,1,,\n"
            ."15.3502,44.2002,T-1,2,unknown,01/02/2026\n"
            ."15.3503,44.2003,T-4,2,healthy,2024-13-01\n"
            ."15.3504,44.2004,T-5,2,healthy,2026-02-31\n";
        $file = UploadedFile::fake()->createWithContent('plants.csv', $csv);

        $preview = $this->actingAs($this->owner)->post($this->url('/plants/import'), ['file' => $file], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(6, $preview->json('total'));
        $this->assertSame(2, $preview->json('valid'));
        $this->assertSame([4, 5, 5, 5, 6, 7], array_column($preview->json('errors'), 'line'));
        $this->assertSame(4, $preview->json('invalid'));

        $this->post($this->url('/plants/import'), ['file' => UploadedFile::fake()->createWithContent('plants.csv', $csv), 'commit' => 1], ['Accept' => 'application/json'])
            ->assertUnprocessable();

        $this->post($this->url('/plants/import'), ['file' => UploadedFile::fake()->createWithContent('plants.csv', $csv), 'commit' => 1, 'skip_invalid' => 1], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('count', 2)->assertJsonPath('skipped', 4);

        $this->assertEqualsCanonicalizing(['T-1', 'T-2'], Plant::query()->withoutGlobalScopes()->pluck('tag_code')->all());
    }

    #[Test]
    public function plants_and_areas_are_imported_from_kml(): void
    {
        $kml = <<<'KML'
            <?xml version="1.0" encoding="UTF-8"?>
            <kml xmlns="http://www.opengis.net/kml/2.2"><Document>
              <Placemark><name>بستان</name><Polygon><outerBoundaryIs><LinearRing><coordinates>
                44.2,15.35,0 44.201,15.35,0 44.201,15.351,0 44.2,15.351,0 44.2,15.35,0
              </coordinates></LinearRing></outerBoundaryIs></Polygon></Placemark>
              <Placemark><name>Tree 1</name><Point><coordinates>44.2005,15.3505,0</coordinates></Point></Placemark>
              <Placemark><name>Tree 2</name><Point><coordinates>44.2006,15.3505</coordinates></Point></Placemark>
            </Document></kml>
            KML;
        $this->actingAs($this->owner);

        $this->post($this->url('/land-units/import'), ['file' => UploadedFile::fake()->createWithContent('farm.kml', $kml), 'type' => 'field', 'commit' => 1], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('created', 1);
        $field = LandUnit::query()->withoutGlobalScopes()->firstOrFail();
        $this->assertSame('بستان', $field->name);

        $this->post($this->url('/plants/import'), ['file' => UploadedFile::fake()->createWithContent('trees.kml', $kml), 'commit' => 1], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('count', 2);
        $this->assertSame(2, Plant::query()->withoutGlobalScopes()->where('land_unit_id', $field->id)->count());
    }

    #[Test]
    public function plants_are_selected_with_a_polygon_and_changed_in_bulk(): void
    {
        $this->actingAs($this->owner);
        $this->postJson($this->url('/plants/grid'), ['geometry' => self::square(), 'row_spacing' => 10, 'plant_spacing' => 10, 'commit' => true])->assertCreated();
        $total = Plant::query()->withoutGlobalScopes()->count();

        $ids = $this->postJson($this->url('/plants/select'), ['geometry' => self::square(44.2, 15.35, 0.0005, 0.0003)])->assertOk()->json('ids');
        $this->assertNotEmpty($ids);
        $this->assertLessThan($total, count($ids));

        $this->postJson($this->url('/plants/bulk'), ['ids' => $ids, 'action' => 'status', 'status' => 'under_treatment'])->assertOk()->assertJsonPath('updated', count($ids));
        $this->assertSame(count($ids), Plant::query()->withoutGlobalScopes()->where('status', 'under_treatment')->count());

        $this->postJson($this->url('/plants/bulk'), ['ids' => $ids, 'action' => 'delete'])->assertOk();
        $this->assertSame($total - count($ids), Plant::query()->withoutGlobalScopes()->whereNull('deleted_at')->count());
    }

    #[Test]
    public function dragged_plants_are_saved_and_change_area_when_they_leave_it(): void
    {
        $geo = app(GeoJson::class);
        $west = LandUnit::query()->create(['organization_id' => $this->organization->id, 'farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'W',
            'geometry' => $geo->toGeometry(self::square(44.2, 15.35, 0.001, 0.001), ['Polygon'])]);
        $east = LandUnit::query()->create(['organization_id' => $this->organization->id, 'farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'E',
            'geometry' => $geo->toGeometry(self::square(44.202, 15.35, 0.001, 0.001), ['Polygon'])]);

        $this->actingAs($this->owner);
        $a = $this->postJson($this->url('/plants'), ['longitude' => 44.2003, 'latitude' => 15.3503])->json('plant');
        $b = $this->postJson($this->url('/plants'), ['longitude' => 44.2005, 'latitude' => 15.3505])->json('plant');
        $this->assertSame($west->id, $a['land_unit_id']);

        // A small nudge inside the block, and a move into the other block.
        $this->postJson($this->url('/plants/move'), ['positions' => [
            ['id' => $a['id'], 'longitude' => 44.20031, 'latitude' => 15.35032],
            ['id' => $b['id'], 'longitude' => 44.2025, 'latitude' => 15.3505],
        ]])->assertOk()->assertJsonPath('moved', 2);

        $a = Plant::query()->withoutGlobalScopes()->findOrFail($a['id']);
        $b = Plant::query()->withoutGlobalScopes()->findOrFail($b['id']);
        $this->assertEqualsWithDelta(44.20031, $a->location->getLongitude(), 1e-7);
        $this->assertEqualsWithDelta(15.35032, $a->location->getLatitude(), 1e-7);
        $this->assertSame($west->id, $a->land_unit_id);
        $this->assertSame($east->id, $b->land_unit_id);
        $this->assertDatabaseHas('activity_log', ['event' => 'plants_moved']);
    }

    #[Test]
    public function plants_cannot_be_dragged_by_workers_or_into_another_farm(): void
    {
        $plant = Plant::query()->create(['organization_id' => $this->organization->id, 'farm_id' => $this->farm->id]);
        $worker = $this->memberOf($this->organization, Role::Worker);
        $worker->farms()->attach($this->farm->id, ['id' => (string) Str::uuid7()]);

        $this->actingAs($worker)->postJson($this->url('/plants/move'), ['positions' => [['id' => $plant->id, 'longitude' => 44.2, 'latitude' => 15.35]]])
            ->assertForbidden();

        $other = $this->farmFor($this->organization);
        $this->actingAs($this->owner)->postJson("/farms/{$other->id}/plants/move", ['positions' => [['id' => $plant->id, 'longitude' => 44.2, 'latitude' => 15.35]]])
            ->assertOk()->assertJsonPath('moved', 0);

        $this->actingAs($this->owner)->postJson($this->url('/plants/move'), ['positions' => [['id' => $plant->id, 'longitude' => 200, 'latitude' => 15.35]]])
            ->assertUnprocessable();
    }

    #[Test]
    public function the_map_features_hold_areas_and_plants(): void
    {
        $this->actingAs($this->owner);
        $this->postJson($this->url('/land-units'), ['type' => 'block', 'name' => 'B', 'geometry' => self::square()])->assertCreated();
        $this->postJson($this->url('/plants'), ['longitude' => 44.2001, 'latitude' => 15.3501, 'status' => 'dead'])->assertCreated();

        $this->getJson($this->url('/map/features'))
            ->assertOk()
            ->assertJsonCount(1, 'land_units.features')
            ->assertJsonCount(1, 'plants.features')
            ->assertJsonPath('plants.features.0.properties.status', 'dead')
            ->assertJsonPath('plants.features.0.properties.color', '#dc2626')
            ->assertJsonPath('plants.features.0.properties.health', null);
    }

    #[Test]
    public function a_scanned_tag_opens_the_plant_card_only_for_people_who_can_see_it(): void
    {
        $plant = Plant::query()->create(['organization_id' => $this->organization->id, 'farm_id' => $this->farm->id, 'tag_code' => 'PABC-1234']);

        $this->actingAs($this->owner)->get('/t/pabc-1234')
            ->assertRedirect(route('farms.plants.show', ['farm' => $this->farm->id, 'plant' => $plant->id]));

        $stranger = $this->memberOf(Organization::factory()->create(), Role::OrgOwner);
        $this->actingAs($stranger)->get('/t/PABC-1234')->assertNotFound();

        $this->actingAs($this->owner)->get("/farms/{$this->farm->id}/plants/{$plant->id}/qr.svg")
            ->assertOk()->assertHeader('Content-Type', 'image/svg+xml');
    }

    #[Test]
    public function supervisors_and_viewers_can_look_but_not_change(): void
    {
        $supervisor = $this->memberOf($this->organization, Role::Supervisor);
        $supervisor->farms()->attach($this->farm->id, ['id' => (string) Str::uuid7()]);
        $viewer = $this->memberOf($this->organization, Role::Viewer);

        $this->actingAs($supervisor)->getJson($this->url('/map/features'))->assertOk();
        $this->actingAs($supervisor)->postJson($this->url('/plants'), ['longitude' => 44.2, 'latitude' => 15.35])->assertForbidden();

        // A viewer has no farm assignment, so cannot open this farm at all.
        $this->actingAs($viewer)->getJson($this->url('/map/features'))->assertForbidden();
    }

    #[Test]
    public function other_organizations_cannot_reach_the_farm_or_its_plants(): void
    {
        $plant = Plant::query()->create(['organization_id' => $this->organization->id, 'farm_id' => $this->farm->id]);
        $other = Organization::factory()->create();
        $otherFarm = $this->farmFor($other);
        $intruder = $this->memberOf($other, Role::OrgOwner);

        $this->actingAs($intruder)->getJson($this->url('/map/features'))->assertForbidden();
        $this->actingAs($intruder)->patchJson($this->url("/plants/{$plant->id}"), ['status' => 'dead'])->assertForbidden();
        // A plant cannot be reached through another farm's address either.
        $this->actingAs($intruder)->getJson("/farms/{$otherFarm->id}/plants/{$plant->id}/panel")->assertNotFound();
        $this->actingAs($this->owner)->getJson('/farms/not-a-uuid/map')->assertNotFound();
    }
}

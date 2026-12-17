<?php

namespace Tests\Feature\Farms;

use App\Domains\Access\Enums\Role;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Domains\Weather\Services\WeatherSync;
use App\Filament\Org\Resources\FarmResource\Pages\EditFarm;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class FarmOutlineTest extends TestCase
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

    /** An irregular outline with a rounded side (many short segments), as freehand drawing or smoothing makes. */
    private static function irregular(): array
    {
        $ring = [[44.2, 15.35], [44.203, 15.35], [44.2035, 15.3512]];
        for ($a = 0; $a <= 180; $a += 15) {
            $ring[] = [44.2015 + 0.0015 * cos(deg2rad($a)), 15.353 + 0.0015 * sin(deg2rad($a))];
        }
        $ring[] = [44.1995, 15.3515];
        $ring[] = [44.2, 15.35];

        return ['type' => 'Polygon', 'coordinates' => [$ring]];
    }

    private function url(string $path = ''): string
    {
        return "/farms/{$this->farm->id}/outline{$path}";
    }

    #[Test]
    public function an_irregular_outline_is_saved_with_its_area_and_shown_on_the_map(): void
    {
        $this->actingAs($this->owner)->putJson($this->url(), ['geometry' => self::irregular()])->assertOk()
            ->assertJsonPath('area_m2', fn ($m2) => $m2 > 100000 && $m2 < 200000);

        $row = DB::selectOne('SELECT GeometryType(boundary) AS type, ST_NPoints(boundary) AS points FROM farms WHERE id = ?', [$this->farm->id]);
        $this->assertSame('MULTIPOLYGON', $row->type);
        $this->assertSame(18, $row->points);
        $this->assertGreaterThan(100000, (float) $this->farm->fresh()->area_m2);

        $this->actingAs($this->owner)->getJson("/farms/{$this->farm->id}/map/features")->assertOk()
            ->assertJsonPath('outline.type', 'MultiPolygon')
            ->assertJsonCount(18, 'outline.coordinates.0.0');
    }

    #[Test]
    public function a_farm_with_an_outline_can_still_be_edited_in_the_panel(): void
    {
        $this->actingAs($this->owner)->putJson($this->url(), ['geometry' => self::irregular()])->assertOk();

        Filament::setCurrentPanel(Filament::getPanel('org'));
        Filament::setTenant($this->organization);
        tenancy()->initialize($this->organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);

        Livewire::test(EditFarm::class, ['record' => $this->farm->id])
            ->assertOk()
            ->fillForm(['name' => 'المزرعة الشمالية'])
            ->call('save')->assertHasNoFormErrors();

        $farm = $this->farm->fresh();
        $this->assertSame('المزرعة الشمالية', $farm->name);
        $this->assertNotNull($farm->boundary, 'saving the form keeps the outline drawn on the map');
    }

    #[Test]
    public function the_outline_can_be_removed_and_bad_shapes_are_refused(): void
    {
        $this->actingAs($this->owner)->putJson($this->url(), ['geometry' => self::irregular()])->assertOk();
        $this->actingAs($this->owner)->putJson($this->url(), ['geometry' => null])->assertOk()->assertJsonPath('area_m2', null);
        $this->assertNull($this->farm->fresh()->boundary);
        $this->actingAs($this->owner)->getJson("/farms/{$this->farm->id}/map/features")->assertJsonPath('outline', null);

        $bowtie = ['type' => 'Polygon', 'coordinates' => [[[44.2, 15.35], [44.21, 15.36], [44.21, 15.35], [44.2, 15.36], [44.2, 15.35]]]];
        $this->actingAs($this->owner)->putJson($this->url(), ['geometry' => $bowtie])->assertUnprocessable()->assertJsonValidationErrors('geometry');
        $this->actingAs($this->owner)->putJson($this->url(), ['geometry' => ['type' => 'LineString', 'coordinates' => [[44.2, 15.35], [44.21, 15.36]]]])
            ->assertUnprocessable();
    }

    #[Test]
    public function only_people_who_manage_the_farm_change_its_outline(): void
    {
        $worker = $this->memberOf($this->organization, Role::Worker);
        $this->farm->users()->attach($worker->id, ['id' => (string) Str::uuid7()]);
        $this->actingAs($worker)->putJson($this->url(), ['geometry' => self::irregular()])->assertForbidden();
    }

    #[Test]
    public function an_outline_is_imported_from_a_file_by_joining_its_shapes(): void
    {
        $collection = ['type' => 'FeatureCollection', 'features' => [
            ['type' => 'Feature', 'properties' => ['name' => 'East'], 'geometry' => MapApiTest::square(44.2, 15.35, 0.001, 0.001)],
            // Touches the first one: joined into a single piece.
            ['type' => 'Feature', 'properties' => [], 'geometry' => MapApiTest::square(44.201, 15.35, 0.001, 0.001)],
            // Separate piece across the road.
            ['type' => 'Feature', 'properties' => [], 'geometry' => MapApiTest::square(44.21, 15.35, 0.001, 0.001)],
            ['type' => 'Feature', 'properties' => [], 'geometry' => ['type' => 'Point', 'coordinates' => [44.2, 15.35]]],
        ]];
        $file = fn () => UploadedFile::fake()->createWithContent('farm.geojson', json_encode($collection));

        $this->actingAs($this->owner)->post($this->url('/import'), ['file' => $file()], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('pieces', 2);
        $this->assertNull($this->farm->fresh()->boundary);

        $this->actingAs($this->owner)->post($this->url('/import'), ['file' => $file(), 'commit' => 1], ['Accept' => 'application/json'])->assertCreated();
        $this->assertSame(2, (int) DB::selectOne('SELECT ST_NumGeometries(boundary) AS n FROM farms WHERE id = ?', [$this->farm->id])->n);

        $empty = UploadedFile::fake()->createWithContent('points.geojson', json_encode(['type' => 'FeatureCollection', 'features' => [$collection['features'][3]]]));
        $this->actingAs($this->owner)->post($this->url('/import'), ['file' => $empty], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file');
    }

    #[Test]
    public function a_farm_with_only_an_outline_gets_weather_for_it(): void
    {
        $this->actingAs($this->owner)->putJson($this->url(), ['geometry' => self::irregular()])->assertOk();
        $location = app(WeatherSync::class)->locationFor($this->farm->fresh());
        $this->assertSame('15.3500', $location->latitude);
        $this->assertSame('44.2000', $location->longitude);
    }
}

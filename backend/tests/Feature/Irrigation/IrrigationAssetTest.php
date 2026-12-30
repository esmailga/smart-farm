<?php

namespace Tests\Feature\Irrigation;

use App\Domains\Access\Enums\Role;
use App\Domains\Equipment\Models\Equipment;
use App\Domains\Equipment\Models\EquipmentType;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Irrigation\Models\IrrigationAsset;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class IrrigationAssetTest extends TestCase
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

    private function url(string $path = ''): string
    {
        return "/farms/{$this->farm->id}/irrigation-assets{$path}";
    }

    private function point(float $lon = 44.2, float $lat = 15.35): array
    {
        return ['type' => 'Point', 'coordinates' => [$lon, $lat]];
    }

    private function area(string $name): string
    {
        return $this->actingAs($this->owner)->postJson("/farms/{$this->farm->id}/land-units", [
            'type' => 'block', 'name' => $name,
            'geometry' => ['type' => 'Polygon', 'coordinates' => [[[44.2, 15.35], [44.201, 15.35], [44.201, 15.351], [44.2, 15.351], [44.2, 15.35]]]],
        ])->assertCreated()->json('land_unit.id');
    }

    #[Test]
    public function wells_tanks_and_pipes_are_drawn_with_their_details(): void
    {
        $this->actingAs($this->owner);
        $well = $this->postJson($this->url(), ['type' => 'well', 'name' => 'البئر الرئيسية', 'geometry' => $this->point(), 'depth_m' => 180, 'flow_rate_m3h' => 25, 'capacity_m3' => 99])
            ->assertCreated()->json('asset');
        $this->assertSame('well', $well['type']);
        $this->assertEquals(180, $well['depth_m']);
        $this->assertNull($well['capacity_m3'], 'Fields of other kinds are dropped');

        $pipe = $this->postJson($this->url(), [
            'type' => 'pipe', 'name' => 'الخط الرئيسي', 'diameter_mm' => 63,
            'geometry' => ['type' => 'LineString', 'coordinates' => [[44.2, 15.35], [44.201, 15.35]]],
        ])->assertCreated()->json('asset');
        $this->assertEqualsWithDelta(107, $pipe['length_m'], 2);

        // The shape must fit the kind.
        $this->postJson($this->url(), ['type' => 'pipe', 'name' => 'x', 'geometry' => $this->point()])->assertUnprocessable()->assertJsonValidationErrors('geometry');
        $this->postJson($this->url(), ['type' => 'tank', 'name' => 'x', 'geometry' => ['type' => 'LineString', 'coordinates' => [[44.2, 15.35], [44.3, 15.35]]]])
            ->assertUnprocessable()->assertJsonValidationErrors('geometry');

        $features = $this->getJson("/farms/{$this->farm->id}/map/features")->assertOk()->json('irrigation.features');
        $this->assertCount(2, $features);
        $this->assertEqualsCanonicalizing(['Point', 'LineString'], array_map(fn ($f) => $f['geometry']['type'], $features));
    }

    #[Test]
    public function a_valve_lists_the_areas_it_waters_and_a_pump_links_to_its_machine(): void
    {
        $north = $this->area('North');
        $south = $this->area('South');
        $this->actingAs($this->owner);

        $valve = $this->postJson($this->url(), ['type' => 'valve', 'name' => 'محبس 1', 'geometry' => $this->point(), 'land_unit_ids' => [$north, $south]])
            ->assertCreated()->json('asset');
        $this->assertEqualsCanonicalizing([$north, $south], $valve['land_unit_ids']);
        $this->patchJson($this->url("/{$valve['id']}"), ['land_unit_ids' => [$south], 'condition' => 'needs_repair'])->assertOk()
            ->assertJsonPath('asset.land_unit_ids', [$south])->assertJsonPath('asset.condition', 'needs_repair');

        // Another farm's area can't be watered from here.
        $other = $this->farmFor($this->organization);
        tenancy()->initialize($this->organization);
        $foreignUnit = LandUnit::query()->create(['farm_id' => $other->id, 'type' => 'block', 'name' => 'Far']);
        $pumpMachine = Equipment::query()->create(['name' => 'مضخة غاطسة', 'farm_id' => $this->farm->id, 'equipment_type_id' => EquipmentType::query()->where('code', 'pump')->value('id')]);
        $farMachine = Equipment::query()->create(['name' => 'Far pump', 'farm_id' => $other->id, 'equipment_type_id' => EquipmentType::query()->where('code', 'pump')->value('id')]);
        tenancy()->end();
        $this->patchJson($this->url("/{$valve['id']}"), ['land_unit_ids' => [$foreignUnit->id]])->assertUnprocessable();

        $pump = $this->postJson($this->url(), ['type' => 'pump', 'name' => 'Pump', 'geometry' => $this->point(44.2005), 'equipment_id' => $pumpMachine->id])
            ->assertCreated()->assertJsonPath('asset.equipment_name', 'مضخة غاطسة')->json('asset');
        $this->patchJson($this->url("/{$pump['id']}"), ['equipment_id' => $farMachine->id])->assertUnprocessable()->assertJsonValidationErrors('equipment_id');

        // Deleting an area or the machine keeps the asset.
        tenancy()->initialize($this->organization);
        $pumpMachine->forceDelete();
        tenancy()->end();
        $this->assertNull(IrrigationAsset::query()->withoutGlobalScopes()->find($pump['id'])->equipment_id);
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_map_offers_irrigation_in_both_languages(string $locale): void
    {
        $this->actingAs($this->owner)->postJson($this->url(), ['type' => 'tank', 'name' => 'Tank', 'geometry' => $this->point(), 'capacity_m3' => 50])->assertCreated();
        $page = $this->get("/farms/{$this->farm->id}/map?lang={$locale}")->assertOk()->viewData('page')['props'];

        $this->assertCount(1, $page['irrigationAssets']);
        $this->assertSame(['well', 'pump', 'tank', 'valve', 'pipe'], array_column($page['options']['irrigation_types'], 'value'));
        $this->assertSame($locale === 'ar' ? 'خزان' : 'Tank', $page['irrigationAssets'][0]['type_label']);
        $this->assertSame($locale === 'ar' ? 'محبس' : 'Valve', $page['options']['irrigation_types'][3]['label']);
    }

    #[Test]
    public function only_people_who_manage_the_farm_change_irrigation(): void
    {
        $id = $this->actingAs($this->owner)->postJson($this->url(), ['type' => 'well', 'name' => 'Well', 'geometry' => $this->point()])->json('asset.id');

        $supervisor = $this->memberOf($this->organization, Role::Supervisor);
        $this->farm->users()->attach($supervisor->id, ['id' => (string) Str::uuid7()]);
        $this->actingAs($supervisor)->get("/farms/{$this->farm->id}/map")->assertOk();
        $this->actingAs($supervisor)->postJson($this->url(), ['type' => 'well', 'name' => 'x', 'geometry' => $this->point()])->assertForbidden();
        $this->actingAs($supervisor)->deleteJson($this->url("/{$id}"))->assertForbidden();

        $outsider = $this->memberOf(Organization::factory()->create(), Role::OrgOwner);
        $this->actingAs($outsider)->patchJson($this->url("/{$id}"), ['name' => 'x'])->assertForbidden();

        $this->actingAs($this->owner)->deleteJson($this->url("/{$id}"))->assertOk();
        $this->assertSoftDeleted('irrigation_assets', ['id' => $id]);
    }
}

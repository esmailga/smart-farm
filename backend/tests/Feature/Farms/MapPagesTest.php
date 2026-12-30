<?php

namespace Tests\Feature\Farms;

use App\Domains\Access\Enums\Role;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Every new web page renders in Arabic and English with translated labels. */
class MapPagesTest extends TestCase
{
    private Farm $farm;

    private User $owner;

    private Plant $plant;

    private LandUnit $block;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $organization = Organization::factory()->create();
        $this->farm = $this->farmFor($organization, ['name' => 'مزرعة الوادي']);
        $this->owner = $this->memberOf($organization, Role::OrgOwner);
        $this->block = LandUnit::query()->create(['organization_id' => $organization->id, 'farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'القطعة أ']);
        $this->plant = Plant::query()->create([
            'organization_id' => $organization->id, 'farm_id' => $this->farm->id, 'land_unit_id' => $this->block->id,
            'tag_code' => 'PTST-0001', 'status' => 'under_treatment', 'row_no' => 3, 'position_no' => 7,
        ]);
    }

    private function visit(string $url, string $locale)
    {
        return $this->actingAs($this->owner)->get($url.(str_contains($url, '?') ? '&' : '?').'lang='.$locale)
            ->assertOk()
            ->assertSee('<html lang="'.$locale.'" dir="'.($locale === 'ar' ? 'rtl' : 'ltr').'">', false);
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_farm_list_renders(string $locale): void
    {
        $this->visit('/farms', $locale)->assertInertia(fn (Assert $page) => $page
            ->component('Farms/Index')
            ->where('translations.farms.title', trans('web.farms.title', [], $locale))
            ->where('organizations.0.farms.0.name', 'مزرعة الوادي')
            ->where('organizations.0.farms.0.plants', 1)
            ->where('organizations.0.farms.0.land_units', 1));
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_map_page_renders_with_translated_options(string $locale): void
    {
        $this->visit("/farms/{$this->farm->id}/map", $locale)->assertInertia(fn (Assert $page) => $page
            ->component('Farms/Map')
            ->where('can.edit', true)
            ->where('landUnits.0.type_label', trans('enums.land_unit_type.block', [], $locale))
            ->where('landUnits.0.plants', 1)
            ->where('options.plant_statuses.1.label', trans('enums.plant_status.under_treatment', [], $locale))
            ->where('options.grid_patterns.1.label', trans('web.grid.patterns.triangular', [], $locale))
            ->where('map.basemap.tiles', config('map.basemap.tiles'))
            ->where('plantUsage.limit', null)
            ->where('plantUsage.used', 1)
            ->where('translations.map.tools.draw_area', trans('web.map.tools.draw_area', [], $locale)));
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_plant_card_renders_with_its_qr_code(string $locale): void
    {
        $this->visit("/farms/{$this->farm->id}/plants/{$this->plant->id}", $locale)->assertInertia(fn (Assert $page) => $page
            ->component('Plants/Show')
            ->where('plant.tag_code', 'PTST-0001')
            ->where('plant.status_label', trans('enums.plant_status.under_treatment', [], $locale))
            ->where('plant.land_unit_path.0.name', 'القطعة أ')
            ->where('plant.tag_url', url('/t/PTST-0001'))
            ->where('qrSvg', fn (string $svg) => str_starts_with($svg, '<svg')));
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_label_sheet_renders_for_an_area(string $locale): void
    {
        $this->visit("/farms/{$this->farm->id}/labels?land_unit={$this->block->id}", $locale)->assertInertia(fn (Assert $page) => $page
            ->component('Plants/Labels')
            ->where('unitName', 'القطعة أ')
            ->where('total', 1)
            ->where('labels.0.tag_code', 'PTST-0001')
            ->where('labels.0.unit', 'القطعة أ'));
    }

    #[Test]
    public function a_supervisor_sees_the_map_without_edit_tools(): void
    {
        $supervisor = $this->memberOf(Organization::query()->findOrFail($this->farm->organization_id), Role::Supervisor);
        $supervisor->farms()->attach($this->farm->id, ['id' => (string) Str::uuid7()]);

        $this->actingAs($supervisor)->get("/farms/{$this->farm->id}/map")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Farms/Map')->where('can.edit', false));

        $this->actingAs($supervisor)->get('/farms')
            ->assertInertia(fn (Assert $page) => $page->has('organizations.0.farms', 1));
    }

    #[Test]
    public function guests_are_sent_to_login(): void
    {
        $this->get('/farms')->assertRedirect('/login');
        $this->get("/farms/{$this->farm->id}/map")->assertRedirect('/login');
        $this->get('/t/PTST-0001')->assertRedirect('/login');
    }
}

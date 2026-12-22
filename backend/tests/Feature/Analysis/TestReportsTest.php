<?php

namespace Tests\Feature\Analysis;

use App\Domains\Access\Enums\Role;
use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Models\MeasurementRange;
use App\Domains\Analysis\Models\TestInterval;
use App\Domains\Analysis\Services\LabTests;
use App\Domains\Analysis\Services\OverdueTests;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Farms\Enums\PlantStatus;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Admin\Resources\TestIntervalResource\Pages\CreateTestInterval;
use App\Filament\Admin\Resources\TestIntervalResource\Pages\EditTestInterval;
use App\Filament\Org\Resources\LabTestResource\Pages\ListLabTests;
use App\Filament\Org\Resources\LabTestResource\Pages\ViewLabTest;
use App\Filament\Org\Widgets\OverdueTests as OverdueWidget;
use App\Filament\Org\Widgets\TestHistoryChart;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Tests on the map, over time and overdue. */
class TestReportsTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $owner;

    private LandUnit $block;

    private LandUnit $row;

    private LandUnit $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create(['default_locale' => 'ar']);
        $this->farm = $this->farmFor($this->organization);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner);
        tenancy()->initialize($this->organization);
        $this->block = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'قطعة أ']);
        $this->row = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'row', 'name' => 'صف 1', 'parent_id' => $this->block->id]);
        $this->other = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'قطعة ب']);
    }

    private function enterPanel(User $user, string $locale): void
    {
        $this->actingAs($user);
        app()->setLocale($locale);
        Filament::setCurrentPanel(Filament::getPanel('org'));
        Filament::setTenant($this->organization);
        tenancy()->initialize($this->organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);
    }

    private function crop(string $code): string
    {
        return Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->firstOrFail()->id;
    }

    /**
     * @param  array<string, mixed>  $sample
     * @param  array<string, mixed>  $results
     */
    private function sample(string $day, ?LandUnit $unit, array $results = [], array $sample = [], AnalysisKind $kind = AnalysisKind::Soil): LabTest
    {
        tenancy()->initialize($this->organization);

        return app(LabTests::class)->create($this->farm, $this->owner, $kind, ['land_unit_id' => $unit?->id, 'sampled_on' => $day, ...$sample], $results)->refresh();
    }

    /** @return list<string> ids of overdue tests */
    private function overdue(): array
    {
        return array_map(fn (array $row) => $row['test']->id, app(OverdueTests::class)->on([$this->farm->id]));
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_map_shows_the_latest_number_of_every_area(string $locale): void
    {
        MeasurementRange::query()->create(['kind' => 'soil', 'measurement' => 'ph', 'low_below' => 6, 'high_above' => 8]);
        $this->sample('2026-01-01', $this->block, ['ph' => ['value' => 5]]);
        $deep = ['depth_from_cm' => 30, 'depth_to_cm' => 60];
        $this->sample('2026-03-01', $this->block, ['ph' => ['value' => 8.5]], $deep);
        $latest = $this->sample('2026-03-01', $this->block, ['ph' => ['value' => 7]], ['depth_from_cm' => 0, 'depth_to_cm' => 30]);
        $this->sample('2026-02-01', null, ['ph' => ['value' => 5.5], 'phosphorus' => ['value' => 9, 'method' => 'olsen']]);
        $this->sample('2026-02-01', $this->other, ['nitrogen' => ['value' => 2]], ['crop_id' => $this->crop('mango')], AnalysisKind::Leaf);

        app()->setLocale($locale);
        $layer = $this->actingAs($this->owner->fresh())->withSession(['locale' => $locale])->getJson("/farms/{$this->farm->id}/map/tests")->assertOk()->json();
        $measurements = collect($layer['measurements'])->keyBy('key');
        $this->assertSame(['soil.ph', 'soil.phosphorus', 'leaf.nitrogen'], $measurements->keys()->sortBy(fn ($k) => ['soil.ph' => 0, 'soil.phosphorus' => 1, 'leaf.nitrogen' => 2][$k])->values()->all());

        $areas = collect($measurements['soil.ph']['areas'])->keyBy('id');
        $this->assertEquals([7, 'suitable', true], [$areas[$this->block->id]['value'], $areas[$this->block->id]['level'], $areas[$this->block->id]['own']]);
        $this->assertStringContainsString($latest->id, $areas[$this->block->id]['url']);
        // Not tested: the row takes its block's number, the other block the whole farm's.
        $this->assertEquals([7, false], [$areas[$this->row->id]['value'], $areas[$this->row->id]['own']]);
        $this->assertEquals([5.5, 'low', false], [$areas[$this->other->id]['value'], $areas[$this->other->id]['level'], $areas[$this->other->id]['own']]);
        $this->assertEquals(5.5, $measurements['soil.ph']['farm']['value']);
        $this->assertSame('unknown', $measurements['soil.phosphorus']['farm']['level']);
        $this->assertSame([$this->other->id], array_column($measurements['leaf.nitrogen']['areas'], 'id'));
        $this->assertNotNull($measurements['leaf.nitrogen']['areas'][0]['crop']);
        $this->assertSame([__('enums.test_level.low'), __('enums.test_level.suitable'), __('enums.test_level.high'), __('web.map.tests.unknown'), __('web.map.tests.none')], array_column($layer['levels'], 'label'));
    }

    #[Test]
    public function people_who_cannot_open_the_farm_get_no_map_layer(): void
    {
        $this->actingAs($this->memberOf($this->organization, Role::AgriEngineer))->getJson("/farms/{$this->farm->id}/map/tests")->assertForbidden();
        $stranger = $this->memberOf(Organization::factory()->create(), Role::OrgOwner);
        $this->assertContains($this->actingAs($stranger)->getJson("/farms/{$this->farm->id}/map/tests")->status(), [403, 404]);
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_chart_shows_comparable_numbers_over_time(string $locale): void
    {
        MeasurementRange::query()->create(['kind' => 'soil', 'measurement' => 'phosphorus', 'method' => 'olsen', 'low_below' => 10]);
        $this->sample('2026-01-01', $this->block, ['phosphorus' => ['value' => 6, 'method' => 'olsen'], 'ph' => ['value' => 7]]);
        $this->sample('2026-02-01', $this->block, ['phosphorus' => ['value' => 50, 'method' => 'bray']]);
        $this->sample('2026-02-15', $this->other, ['phosphorus' => ['value' => 60, 'method' => 'olsen']]);
        $latest = $this->sample('2026-03-01', $this->block, ['phosphorus' => ['value' => 12, 'method' => 'olsen'], 'potassium' => ['value' => 100]]);

        $history = app(LabTests::class)->history($latest);
        $this->assertSame(['phosphorus'], array_keys($history));
        $this->assertSame([6.0, 12.0], array_column($history['phosphorus']['points'], 'value'));
        $this->assertSame([10.0, null], [$history['phosphorus']['low_below'], $history['phosphorus']['high_above']]);

        $this->enterPanel($this->owner, $locale);
        Livewire::test(ViewLabTest::class, ['record' => $latest->id])->assertOk()->assertSeeLivewire(TestHistoryChart::class);
        $data = Livewire::test(TestHistoryChart::class, ['record' => $latest])->assertOk()
            ->assertSee(__('sections.test_history'))->assertSee(__('enums.measurement.phosphorus'))->assertSet('filter', 'phosphorus');
        $chart = (fn () => $this->getData())->call($data->instance());
        $this->assertCount(2, $chart['datasets']);
        $this->assertSame(__('fields.low_below'), $chart['datasets'][1]['label']);
        $this->assertSame([6.0, 12.0], $chart['datasets'][0]['data']);

        $single = $this->sample('2026-03-01', $this->other, ['ph' => ['value' => 7]]);
        Livewire::test(ViewLabTest::class, ['record' => $single->id])->assertOk()->assertDontSeeLivewire(TestHistoryChart::class);
    }

    #[Test]
    public function nothing_is_overdue_until_the_superadmin_sets_how_often(): void
    {
        $this->travelTo('2026-12-01 12:00');
        $old = $this->sample('2024-01-01', $this->block);
        $this->assertSame([], $this->overdue());

        TestInterval::query()->create(['kind' => 'soil', 'months' => 12]);
        $this->assertSame([$old->id], $this->overdue());
        TestInterval::query()->update(['months' => 36]);
        $this->assertSame([], $this->overdue());
    }

    #[Test]
    public function a_test_becomes_overdue_the_day_after_it_is_due_by_the_farms_clock(): void
    {
        $this->farm->update(['timezone' => 'Asia/Aden']);
        TestInterval::query()->create(['kind' => 'soil', 'months' => 6]);
        $test = $this->sample('2026-03-10', $this->block);
        $this->travelTo('2026-09-10 20:00');
        $this->assertSame([], $this->overdue());
        // 21:30 UTC is already the 11th in Aden.
        $this->travelTo('2026-09-10 21:30');
        $this->assertSame([$test->id], $this->overdue());
    }

    #[Test]
    public function the_crops_own_time_wins_and_leaves_of_each_crop_count_apart(): void
    {
        $this->travelTo('2026-12-01 12:00');
        TestInterval::query()->create(['kind' => 'leaf', 'months' => 24]);
        TestInterval::query()->create(['kind' => 'leaf', 'crop_id' => $this->crop('mango'), 'months' => 6]);
        $mango = $this->sample('2026-01-01', $this->block, [], ['crop_id' => $this->crop('mango')], AnalysisKind::Leaf);
        $this->sample('2026-01-02', $this->block, [], ['crop_id' => $this->crop('banana')], AnalysisKind::Leaf);
        $this->assertSame([$mango->id], $this->overdue());
    }

    #[Test]
    public function what_grows_in_the_place_now_decides_how_often(): void
    {
        $this->travelTo('2026-12-01 12:00');
        TestInterval::query()->create(['kind' => 'soil', 'months' => 24]);
        TestInterval::query()->create(['kind' => 'soil', 'crop_id' => $this->crop('banana'), 'months' => 6]);
        TestInterval::query()->create(['kind' => 'leaf', 'months' => 6]);
        // Nothing sown yet: the crop on the test decides, and soil without one takes the time for all crops.
        $soil = $this->sample('2026-01-01', $this->row);
        $leaf = $this->sample('2026-01-02', $this->block, [], ['crop_id' => $this->crop('mango')], AnalysisKind::Leaf);
        $this->assertSame([$leaf->id], $this->overdue());

        // Bananas are sown on the block: its row's soil follows them, and mango leaves need no new test.
        $this->block->update(['crop_id' => $this->crop('banana'), 'planted_on' => '2026-02-01']);
        $this->assertSame([$soil->id], $this->overdue());

        // Mango trees stand there too.
        $tree = Plant::query()->create(['farm_id' => $this->farm->id, 'land_unit_id' => $this->block->id, 'crop_id' => $this->crop('mango'), 'status' => 'healthy']);
        $this->assertSame([$soil->id, $leaf->id], $this->overdue());
        $tree->update(['status' => PlantStatus::Removed]);
        $this->assertSame([$soil->id], $this->overdue());
    }

    #[Test]
    public function newer_tests_around_the_area_and_open_requests_stop_the_reminder(): void
    {
        $this->travelTo('2026-12-01 12:00');
        TestInterval::query()->create(['kind' => 'soil', 'months' => 12]);
        $row = $this->sample('2025-01-01', $this->row);
        $other = $this->sample('2025-02-01', $this->other);
        $this->assertSame([$row->id, $other->id], $this->overdue());

        $this->sample('2026-06-01', $this->block);
        $this->assertSame([$other->id], $this->overdue());

        $request = $this->sample('2026-06-01', $this->other);
        $request->update(['sampled_on' => null, 'due_on' => '2026-12-05']);
        $this->assertSame([], $this->overdue());
        // The request itself is late once its date passes.
        $this->travelTo('2026-12-07 12:00');
        $this->assertSame([$request->id], $this->overdue());

        $request->delete();
        $this->assertSame([$other->id], $this->overdue());
        $this->other->delete();
        $this->assertSame([], $this->overdue());
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_tests_list_shows_what_is_overdue(string $locale): void
    {
        $this->travelTo('2026-12-01 12:00');
        $this->enterPanel($this->owner, $locale);
        $this->sample('2025-01-01', $this->block);
        $request = $this->sample('2026-06-01', $this->other);
        $request->update(['sampled_on' => null, 'due_on' => '2026-11-20']);
        TestInterval::query()->create(['kind' => 'soil', 'months' => 12]);
        $date = fn (string $day) => now()->parse($day)->translatedFormat('j F Y');

        Livewire::test(ListLabTests::class)->assertOk()->assertSeeLivewire(OverdueWidget::class);
        Livewire::test(OverdueWidget::class)->assertSee(__('sections.overdue_tests').' (2)')->assertSee('قطعة أ')
            ->assertSee(__('fields.overdue_interval', ['last' => $date('2025-01-01'), 'date' => $date('2026-01-01')]))
            ->assertSee(__('fields.overdue_request', ['date' => $date('2026-11-20')]));

        // Someone who works on no farm sees none of it.
        $this->enterPanel($this->memberOf($this->organization, Role::AgriEngineer), $locale);
        Livewire::test(ListLabTests::class)->assertOk()->assertDontSeeLivewire(OverdueWidget::class);
        $this->assertSame([], OverdueWidget::rows());
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_superadmin_sets_how_often_and_duplicates_are_refused(string $locale): void
    {
        $this->actingAs(User::factory()->platformAdmin()->create(['locale' => $locale]));
        app()->setLocale($locale);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $form = fn (array $data) => Livewire::test(CreateTestInterval::class)->fillForm($data)->call('create');

        $form(['kind' => 'soil'])->assertHasFormErrors(['months' => 'required']);
        $form(['kind' => 'soil', 'months' => 0])->assertHasFormErrors(['months']);
        $form(['kind' => 'soil', 'months' => 12])->assertHasNoFormErrors();
        $form(['kind' => 'soil', 'months' => 6])->assertHasFormErrors(['kind'])->assertSee(__('messages.test_interval_exists'));
        $form(['kind' => 'soil', 'crop_id' => $this->crop('mango'), 'months' => 6])->assertHasNoFormErrors();

        // Water has no crop: changing the kind drops it.
        $mango = TestInterval::query()->whereNotNull('crop_id')->firstOrFail();
        Livewire::test(EditTestInterval::class, ['record' => $mango->id])->fillForm(['kind' => 'water'])->call('save')->assertHasNoFormErrors();
        $this->assertNull($mango->refresh()->crop_id);
    }

    #[Test]
    public function only_the_superadmin_opens_the_repeat_times(): void
    {
        $this->actingAs($this->owner)->get('/admin/test-intervals')->assertForbidden();
    }
}

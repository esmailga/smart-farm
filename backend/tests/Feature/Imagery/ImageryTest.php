<?php

namespace Tests\Feature\Imagery;

use App\Domains\Access\Enums\Role;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Imagery\Jobs\RefreshFarmImagery;
use App\Domains\Imagery\Models\ImageryAlert;
use App\Domains\Imagery\Models\ImageryOverlay;
use App\Domains\Imagery\Models\ImageryScene;
use App\Domains\Imagery\Models\ImageryStat;
use App\Domains\Imagery\Models\ImageryWeakSpot;
use App\Domains\Imagery\Notifications\ImageryAlertsRaised;
use App\Domains\Imagery\Services\ImageryAlerts;
use App\Domains\Imagery\Services\ImageryRefresher;
use App\Domains\Reports\Reports\ImageryReport;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ImageryTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $owner;

    private User $manager;

    private User $doctor;

    private User $worker;

    private LandUnit $block;

    private LandUnit $field;

    private ?Subscription $subscription = null;

    /** A 1×1 transparent PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        CarbonImmutable::setTestNow('2026-12-17 06:00:00');
        Storage::fake('local');
        $this->organization = Organization::factory()->create();
        $this->farm = $this->farmFor($this->organization, ['name' => 'مزرعة الوادي', 'timezone' => 'Asia/Aden']);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner, ['locale' => 'ar']);
        $this->manager = $this->memberOf($this->organization, Role::FarmManager, ['locale' => 'en']);
        $this->doctor = $this->memberOf($this->organization, Role::AgriDoctor);
        $this->worker = $this->memberOf($this->organization, Role::Supervisor);
        foreach ([$this->doctor, $this->worker] as $member) {
            $this->farm->users()->attach($member->id, ['id' => (string) str()->uuid7()]);
        }

        // An irregular farm: a freehand outline, a block with a rounded side, a field, and a row (too thin for imagery).
        DB::update("UPDATE farms SET boundary = ST_Multi(ST_GeomFromText('POLYGON((44.200 15.350, 44.206 15.350, 44.207 15.354, 44.203 15.357, 44.199 15.355, 44.200 15.350))', 4326)) WHERE id = ?", [$this->farm->id]);
        tenancy()->initialize($this->organization);
        $this->block = $this->area('block', 'قطعة البن', 'POLYGON((44.2005 15.3505, 44.2030 15.3505, 44.2035 15.3520, 44.2025 15.3530, 44.2005 15.3525, 44.2005 15.3505))');
        $this->field = $this->area('field', 'حقل البطاطس', 'POLYGON((44.2040 15.3505, 44.2058 15.3505, 44.2062 15.3530, 44.2040 15.3530, 44.2040 15.3505))');
        $this->area('row', 'صف 1', 'LINESTRING(44.2006 15.3506, 44.2029 15.3506)');
        tenancy()->end();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function area(string $type, string $name, string $wkt): LandUnit
    {
        $unit = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => $type, 'name' => $name]);
        DB::update('UPDATE land_units SET geometry = ST_GeomFromText(?, 4326) WHERE id = ?', [$wkt, $unit->id]);

        return $unit;
    }

    private function withImagery(): void
    {
        $this->subscription ??= $this->subscribe($this->farm, 'basic', ['satellite_imagery']);
        app(Entitlements::class)->flush();
    }

    /**
     * One scene from the worker: NDVI mean per area id (null = too cloudy there) and
     * weak spots per area id and index.
     */
    private static function scene(string $key, string $datetime, array $ndvi, array $weakSpots = []): array
    {
        $areas = [];
        foreach ($ndvi as $id => $mean) {
            $stats = fn (float $m) => ['pixels' => 40, 'cloud_pct' => 2.5, 'mean' => $m, 'min' => $m - 0.2, 'max' => $m + 0.1, 'p10' => $m - 0.1, 'p90' => $m + 0.05, 'std' => 0.06];
            $areas[] = $mean === null
                ? ['id' => $id, 'cloud_pct' => 85.0, 'usable' => false, 'indices' => []]
                : ['id' => $id, 'cloud_pct' => 2.5, 'usable' => true, 'indices' => ['ndvi' => $stats($mean), 'ndre' => $stats($mean / 2), 'ndwi' => $stats($mean / 3), 'evi' => $stats($mean * 0.8)],
                    'weak_spots' => ['ndvi' => [], 'ndre' => [], 'ndwi' => [], 'evi' => [], ...$weakSpots[$id] ?? []]];
        }
        $usable = array_filter($ndvi, fn ($m) => $m !== null) !== [];
        $corners = [[44.199, 15.357], [44.207, 15.357], [44.207, 15.350], [44.199, 15.350]];

        return [
            'id' => $key, 'datetime' => $datetime, 'platform' => 'sentinel-2a', 'cloud_cover' => 12.0, 'areas' => $areas,
            'overlays' => $usable ? ['ndvi' => ['png' => self::PNG, 'coordinates' => $corners], 'ndwi' => ['png' => self::PNG, 'coordinates' => $corners]] : [],
        ];
    }

    /** A weak spot from the worker: a box from its south-west corner, sides in degrees. */
    private static function spot(float $lon, float $lat, float $side = 0.0004, int $size = 1800): array
    {
        [$east, $north] = [$lon + $side, $lat + $side];

        return ['geometry' => ['type' => 'Polygon', 'coordinates' => [[[$lon, $lat], [$east, $lat], [$east, $north], [$lon, $north], [$lon, $lat]]]], 'area_m2' => $size, 'value' => 0.41, 'usual' => 0.66];
    }

    /** @param  list<array<string, mixed>>  $scenes */
    private function fakeWorker(array $scenes, bool $more = false): void
    {
        Http::fake(['imagery-worker:8001/process' => Http::response(['scenes' => $scenes, 'more' => $more])]);
    }

    private function url(string $path = ''): string
    {
        return "/farms/{$this->farm->id}/{$path}";
    }

    #[Test]
    public function farms_without_the_add_on_are_not_processed(): void
    {
        Http::fake();
        $this->assertNull(app(ImageryRefresher::class)->refresh($this->farm));
        Http::assertNothingSent();

        $this->actingAs($this->owner)->get($this->url('imagery'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Imagery/Show')->where('enabled', false)->where('scenes', []));
        $this->actingAs($this->owner)->getJson($this->url('map/imagery'))->assertForbidden();
        $this->actingAs($this->owner)->get($this->url('map'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('urls.imagery', null)->where('urls.imagery_layer', null));
    }

    #[Test]
    public function the_first_run_fetches_a_year_of_scenes_for_the_drawn_areas(): void
    {
        $this->withImagery();
        $this->fakeWorker([
            self::scene('S2A_38PLB_20261012_0_L2A', '2026-10-12T07:42:10Z', [$this->block->id => 0.62, $this->field->id => 0.41]),
            self::scene('S2B_38PLB_20261017_0_L2A', '2026-10-17T07:42:10Z', [$this->block->id => null, $this->field->id => null]),
            self::scene('S2A_38PLB_20261022_0_L2A', '2026-10-22T07:42:10Z', [$this->block->id => 0.64, $this->field->id => null]),
        ]);

        $result = app(ImageryRefresher::class)->refresh($this->farm);
        $this->assertSame(['scenes' => 3, 'usable' => 2, 'more' => false], $result);

        Http::assertSent(function (Request $request) {
            $areas = collect($request['areas'])->pluck('id')->sort()->values()->all();

            return $request['from'] === '2025-12-17' && $request['to'] === '2026-12-17'
                && $areas === collect([$this->block->id, $this->field->id])->sort()->values()->all()   // the row is left out
                && $request['mask']['type'] === 'MultiPolygon'                                         // overlays cover the whole outline
                && abs($request['bbox'][0] - 44.199) < 1e-6 && abs($request['bbox'][3] - 15.357) < 1e-6
                && $request['max_area_cloud'] == 20 && isset($request['ramps']['ndvi']) && $request['skip_scenes'] === []
                && $request['weak_spots']['min_difference']['ndvi'] == 0.1 && $request['weak_spots']['min_pixels'] === 4;
        });

        $this->assertSame(3, ImageryScene::query()->withoutGlobalScopes()->count());
        $this->assertFalse(ImageryScene::query()->withoutGlobalScopes()->where('scene_key', 'S2B_38PLB_20261017_0_L2A')->value('usable'));
        $this->assertSame(12, ImageryStat::query()->withoutGlobalScopes()->count());   // 3 clear area-scenes × 4 indices
        $stat = ImageryStat::query()->withoutGlobalScopes()->where('land_unit_id', $this->block->id)->where('index', 'ndvi')->orderBy('acquired_on')->first();
        $this->assertSame('2026-10-12', $stat->acquired_on->toDateString());
        $this->assertEqualsWithDelta(0.62, $stat->mean, 1e-6);
        $this->assertSame(40, $stat->pixels);

        $overlay = ImageryOverlay::query()->withoutGlobalScopes()->where('index', 'ndvi')->firstOrFail();
        Storage::disk('local')->assertExists($overlay->path);
        $this->assertCount(4, $overlay->coordinates);
        $this->assertNotNull($this->farm->fresh()->imagery_checked_at);

        // The next run only looks back a few days and skips scenes it already has.
        Http::fake(['imagery-worker:8001/process' => Http::response(['scenes' => [], 'more' => false])]);
        app(ImageryRefresher::class)->refresh($this->farm->fresh());
        Http::assertSent(fn (Request $request) => $request['from'] === '2026-12-07');
    }

    #[Test]
    public function more_scenes_are_fetched_in_further_calls(): void
    {
        $this->withImagery();
        Http::fakeSequence('imagery-worker:8001/process')
            ->push(['scenes' => [self::scene('S2A_1', '2026-09-01T07:40:00Z', [$this->block->id => 0.5])], 'more' => true])
            ->push(['scenes' => [self::scene('S2A_2', '2026-09-06T07:40:00Z', [$this->block->id => 0.52])], 'more' => false]);

        $this->assertSame(['scenes' => 2, 'usable' => 2, 'more' => false], app(ImageryRefresher::class)->refresh($this->farm));
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request['skip_scenes'] === ['S2A_1']);
    }

    #[Test]
    public function a_long_download_continues_in_further_turns_of_the_job(): void
    {
        $this->withImagery();
        config(['imagery.timeout' => config('imagery.job_seconds')]);   // no time left for a second call
        Http::fakeSequence('imagery-worker:8001/process')
            ->push(['scenes' => [self::scene('S2A_1', '2026-09-01T07:40:00Z', [$this->block->id => 0.5])], 'more' => true])
            ->push(['scenes' => [self::scene('S2A_2', '2026-09-06T07:40:00Z', [$this->block->id => 0.52])], 'more' => false]);

        $first = (new RefreshFarmImagery($this->farm->id))->withFakeQueueInteractions();
        app()->call([$first, 'handle']);
        $first->assertReleased();
        Http::assertSentCount(1);
        $this->assertNull($this->farm->fresh()->imagery_checked_at);

        $second = (new RefreshFarmImagery($this->farm->id))->withFakeQueueInteractions();
        app()->call([$second, 'handle']);
        $second->assertNotReleased();
        Http::assertSent(fn (Request $request) => $request['skip_scenes'] === ['S2A_1']);
        $this->assertNotNull($this->farm->fresh()->imagery_checked_at);
    }

    #[Test]
    public function a_clear_ndvi_drop_raises_one_alert_for_managers_and_doctors(): void
    {
        Notification::fake();
        $this->withImagery();
        $this->fakeWorker([
            self::scene('S2A_a', '2026-10-27T07:40:00Z', [$this->block->id => 0.66, $this->field->id => 0.40]),
            self::scene('S2A_b', '2026-11-16T07:40:00Z', [$this->block->id => 0.64, $this->field->id => 0.42]),
            self::scene('S2A_c', '2026-12-01T07:40:00Z', [$this->block->id => 0.65, $this->field->id => 0.41]),
            // New scene: the block fell from about 0.65 to 0.50 (−23 %); the field moved only a little.
            self::scene('S2A_d', '2026-12-11T07:40:00Z', [$this->block->id => 0.50, $this->field->id => 0.38]),
        ]);
        app(ImageryRefresher::class)->refresh($this->farm);

        $alert = ImageryAlert::query()->withoutGlobalScopes()->sole();
        $this->assertSame($this->block->id, $alert->land_unit_id);
        $this->assertSame('2026-12-11', $alert->acquired_on->toDateString());
        $this->assertEqualsWithDelta(0.65, $alert->baseline, 1e-4);
        $this->assertEqualsWithDelta(23.08, $alert->drop_pct, 0.01);
        $this->assertNotNull($alert->notified_at);

        Notification::assertSentTo([$this->owner, $this->manager, $this->doctor], ImageryAlertsRaised::class);
        Notification::assertNotSentTo($this->worker, ImageryAlertsRaised::class);

        $message = (new ImageryAlertsRaised($this->farm->id, [$alert->id]))->toDatabase($this->manager);
        $this->assertStringContainsString('NDVI 0.50', $message['body']);
        $this->assertStringContainsString('23%', $message['body']);
        $this->assertStringContainsString('land_unit_id='.$this->block->id, json_encode($message['actions'], JSON_UNESCAPED_SLASHES));
        $arabic = (new ImageryAlertsRaised($this->farm->id, [$alert->id]))->toDatabase($this->owner);
        $this->assertStringContainsString('انخفض', $arabic['title']);

        // Looking again does not repeat the alert.
        app(ImageryAlerts::class)->evaluate($this->farm);
        $this->assertSame(1, ImageryAlert::query()->withoutGlobalScopes()->count());
    }

    #[Test]
    public function the_page_map_layer_and_overlay_images_are_shown_to_people_who_can_see_the_farm(): void
    {
        $this->withImagery();
        $this->fakeWorker([
            self::scene('S2A_a', '2026-10-27T07:40:00Z', [$this->block->id => 0.66, $this->field->id => 0.40]),
            self::scene('S2A_b', '2026-11-16T07:40:00Z', [$this->block->id => 0.64, $this->field->id => 0.42]),
            self::scene('S2A_c', '2026-12-11T07:40:00Z', [$this->block->id => 0.50, $this->field->id => 0.41]),
        ]);
        app(ImageryRefresher::class)->refresh($this->farm);

        $this->actingAs($this->owner)->get($this->url('imagery'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Imagery/Show')
                ->where('enabled', true)->where('has_areas', true)
                ->has('scenes', 3)->where('scenes.0.date', '2026-12-11')
                ->has('areas', 2)->where('areas.0.name', 'حقل البطاطس')->has('areas.1.series.ndvi', 3)
                ->where('areas.1.latest.ndvi', 0.5)->where('areas.1.latest.change', -0.14)
                ->has('alerts', 1)->where('alerts.0.case_url', fn ($url) => str_contains($url, 'land_unit_id='.$this->block->id))
                ->has('report.months', 12)->where('report.areas.1.months.2026-12', 0.5)
                ->where('urls.refresh', fn ($url) => $url !== null));

        $this->actingAs($this->owner)->get($this->url('map'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('urls.imagery_layer', route('farms.map.imagery', $this->farm)));
        $layer = $this->actingAs($this->worker)->getJson($this->url('map/imagery'))->assertOk()
            ->assertJsonCount(3, 'scenes')->assertJsonCount(4, 'legends')->json();
        $this->assertArrayHasKey('ndvi', $layer['scenes'][0]['overlays']);

        $this->actingAs($this->worker)->get($layer['scenes'][0]['overlays']['ndvi']['url'])->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->actingAs($this->worker)->get($this->url('imagery'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('urls.refresh', null));

        // Someone from another organization sees nothing.
        $stranger = $this->memberOf(Organization::factory()->create(), Role::OrgOwner);
        $this->actingAs($stranger)->get($layer['scenes'][0]['overlays']['ndvi']['url'])->assertForbidden();
        $this->actingAs($stranger)->getJson($this->url('map/imagery'))->assertForbidden();
    }

    #[Test]
    public function managers_can_ask_for_new_images_and_the_command_queues_farms_with_the_add_on(): void
    {
        Queue::fake();
        $this->actingAs($this->manager)->postJson($this->url('imagery/refresh'))->assertForbidden();   // no add-on
        $this->withImagery();
        $this->actingAs($this->worker)->postJson($this->url('imagery/refresh'))->assertForbidden();
        $this->actingAs($this->manager)->postJson($this->url('imagery/refresh'))->assertStatus(202);
        Queue::assertPushed(RefreshFarmImagery::class, fn (RefreshFarmImagery $job) => $job->farmId === $this->farm->id);

        // The command queues every farm with the add-on, once: this farm is already waiting.
        $other = $this->farmFor($this->organization);
        $this->subscribe($other, 'basic', ['satellite_imagery']);
        $this->farmFor($this->organization);   // no add-on: not queued
        app(Entitlements::class)->flush();
        $this->artisan('imagery:refresh')->assertSuccessful();
        Queue::assertPushed(RefreshFarmImagery::class, 2);
        Queue::assertPushed(RefreshFarmImagery::class, fn (RefreshFarmImagery $job) => $job->farmId === $other->id);
    }

    #[Test]
    public function the_command_can_process_a_farm_right_away(): void
    {
        $this->withImagery();
        $this->fakeWorker([self::scene('S2A_a', '2026-12-11T07:40:00Z', [$this->block->id => 0.6, $this->field->id => 0.4])]);
        $this->artisan('imagery:refresh', ['--sync' => true, '--farm' => $this->farm->id])->assertSuccessful();
        $this->assertSame(1, ImageryScene::query()->withoutGlobalScopes()->count());
    }

    #[Test]
    public function the_vegetation_report_averages_each_month(): void
    {
        $this->withImagery();
        $this->fakeWorker([
            self::scene('S2A_a', '2026-11-02T07:40:00Z', [$this->block->id => 0.6, $this->field->id => 0.3]),
            self::scene('S2A_b', '2026-11-22T07:40:00Z', [$this->block->id => 0.7, $this->field->id => null]),
            self::scene('S2A_c', '2026-12-05T07:40:00Z', [$this->block->id => 0.66, $this->field->id => 0.35]),
        ]);
        app(ImageryRefresher::class)->refresh($this->farm);

        $report = ImageryReport::compute($this->farm, '2026-10-01', '2026-12-31');
        $this->assertSame(['2026-10', '2026-11', '2026-12'], $report['months']);
        $block = collect($report['areas'])->firstWhere('id', $this->block->id);
        $this->assertSame(['2026-10' => null, '2026-11' => 0.65, '2026-12' => 0.66], $block['months']);
        $this->assertSame(3, $block['scenes']);
        $ndwi = ImageryReport::compute($this->farm, '2026-10-01', '2026-12-31', 'ndwi');
        $this->assertEqualsWithDelta(0.1, collect($ndwi['areas'])->firstWhere('id', $this->field->id)['months']['2026-11'], 1e-3);
    }

    #[Test]
    public function weak_spots_are_listed_per_image_and_index_with_how_often_they_were_there_before(): void
    {
        $this->withImagery();
        $id = $this->block->id;
        $this->fakeWorker([
            // Too long ago to compare with.
            self::scene('S2A_0', '2026-09-20T07:40:00Z', [$id => 0.6], [$id => ['ndvi' => [self::spot(44.2010, 15.3510)]]]),
            self::scene('S2A_1', '2026-11-11T07:40:00Z', [$id => 0.6], [$id => ['ndvi' => [self::spot(44.2010, 15.3510)]]]),
            self::scene('S2A_2', '2026-11-21T07:40:00Z', [$id => 0.6]),
            // The block is under cloud: this image says nothing about it.
            self::scene('S2A_3', '2026-11-26T07:40:00Z', [$id => null, $this->field->id => 0.5]),
            // Covers only a quarter of the spot.
            self::scene('S2A_4', '2026-12-01T07:40:00Z', [$id => 0.6], [$id => ['ndvi' => [self::spot(44.2012, 15.3512)]]]),
            self::scene('S2A_5', '2026-12-11T07:40:00Z', [$id => 0.6], [$id => [
                'ndvi' => [self::spot(44.2020, 15.3515, 0.0002, 500), self::spot(44.2010, 15.3510)],
                'ndre' => [self::spot(44.2010, 15.3510)],
            ]]),
        ]);
        app(ImageryRefresher::class)->refresh($this->farm);

        $scenes = $this->actingAs($this->owner)->getJson($this->url('map/imagery'))->assertOk()->json('scenes');
        $url = $scenes[0]['weak_spots_url'];
        $spots = $this->getJson($url.'?index=ndvi')->assertOk()->assertJsonCount(2, 'spots')->json('spots');
        $this->assertSame([1800, 500], array_column($spots, 'area_m2'));   // largest first
        $this->assertSame(['قطعة البن', 0.41, 0.66], [$spots[0]['area'], $spots[0]['value'], $spots[0]['usual']]);
        $this->assertSame([3, 1], [$spots[0]['earlier'], $spots[0]['seen']]);
        $this->assertSame([3, 0], [$spots[1]['earlier'], $spots[1]['seen']]);
        $this->assertSame('Polygon', $spots[0]['geometry']['type']);
        $this->assertEqualsWithDelta(44.2010, $spots[0]['geometry']['coordinates'][0][0][0], 1e-6);
        $this->assertStringContainsString('land_unit_id='.$id, $spots[0]['case_url']);
        $this->getJson($url.'?index=ndre')->assertJsonCount(1, 'spots')->assertJsonPath('spots.0.seen', 0);
        $this->getJson($url.'?index=ndwi')->assertJsonCount(0, 'spots');
        $this->getJson($url.'?index=colour')->assertUnprocessable();

        // Nothing clear before it to compare with.
        $first = $this->getJson(collect($scenes)->firstWhere('date', '2026-09-20')['weak_spots_url'].'?index=ndvi')->json('spots.0');
        $this->assertSame([0, 0], [$first['earlier'], $first['seen']]);

        // An area that was removed from the map takes its weak spots with it.
        tenancy()->initialize($this->organization);
        $this->block->delete();
        tenancy()->end();
        $this->getJson($url.'?index=ndvi')->assertJsonCount(0, 'spots');
    }

    #[Test]
    public function weak_spots_follow_the_farm_permissions_and_the_add_on(): void
    {
        $this->withImagery();
        $this->fakeWorker([self::scene('S2A_1', '2026-12-11T07:40:00Z', [$this->block->id => 0.6], [$this->block->id => ['ndvi' => [self::spot(44.2010, 15.3510)]]])]);
        app(ImageryRefresher::class)->refresh($this->farm);
        $scene = ImageryScene::query()->withoutGlobalScopes()->sole();
        $path = "map/imagery/{$scene->id}/weak-spots?index=ndvi";

        $this->actingAs($this->worker)->getJson($this->url($path))->assertOk()->assertJsonCount(1, 'spots');
        $stranger = $this->memberOf(Organization::factory()->create(), Role::OrgOwner);
        $this->actingAs($stranger)->getJson($this->url($path))->assertForbidden();

        // Another farm of the same organization cannot open this farm's image; without the add-on nobody can.
        $other = $this->farmFor($this->organization);
        $this->actingAs($this->owner)->getJson("/farms/{$other->id}/{$path}")->assertNotFound();
        $scene->replicate()->fill(['farm_id' => $other->id])->save();
        $moved = ImageryScene::query()->withoutGlobalScopes()->where('farm_id', $other->id)->sole();
        $this->getJson("/farms/{$other->id}/map/imagery/{$moved->id}/weak-spots?index=ndvi")->assertForbidden();
    }

    #[Test]
    public function recent_images_stored_before_weak_spots_existed_are_read_once_more(): void
    {
        $this->withImagery();
        $old = self::scene('S2A_old', '2026-08-01T07:40:00Z', [$this->block->id => 0.6]);
        $recent = self::scene('S2A_recent', '2026-11-20T07:40:00Z', [$this->block->id => 0.6]);
        foreach ([&$old, &$recent] as &$scene) {
            unset($scene['areas'][0]['weak_spots']);
        }
        unset($scene);
        Http::fakeSequence('imagery-worker:8001/process')
            ->push(['scenes' => [$old, $recent], 'more' => false])
            ->push(['scenes' => [self::scene('S2A_recent', '2026-11-20T07:40:00Z', [$this->block->id => 0.6], [$this->block->id => ['ndvi' => [self::spot(44.2010, 15.3510)]]])], 'more' => false])
            ->push(['scenes' => [], 'more' => false]);

        app(ImageryRefresher::class)->refresh($this->farm);
        $this->assertSame([null, null], array_column($this->actingAs($this->owner)->getJson($this->url('map/imagery'))->json('scenes'), 'weak_spots_url'));

        app(ImageryRefresher::class)->refresh($this->farm->fresh());
        Http::assertSent(fn (Request $request) => $request['from'] === '2026-11-20' && ! in_array('S2A_recent', $request['skip_scenes'], true));
        $this->assertSame(1, ImageryWeakSpot::query()->withoutGlobalScopes()->count());
        $this->assertSame(2, ImageryScene::query()->withoutGlobalScopes()->count());
        $this->assertSame(8, ImageryStat::query()->withoutGlobalScopes()->count());   // not stored twice

        app(ImageryRefresher::class)->refresh($this->farm->fresh());
        Http::assertSent(fn (Request $request) => $request['from'] === '2026-12-07');
    }
}

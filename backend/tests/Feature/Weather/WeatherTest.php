<?php

namespace Tests\Feature\Weather;

use App\Domains\Access\Enums\Role;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Models\Season;
use App\Domains\Tenancy\Models\Organization;
use App\Domains\Weather\Enums\SprayRating;
use App\Domains\Weather\Enums\WeatherAlertKind;
use App\Domains\Weather\Models\FarmWeatherSetting;
use App\Domains\Weather\Models\WeatherAlert;
use App\Domains\Weather\Models\WeatherDay;
use App\Domains\Weather\Models\WeatherHour;
use App\Domains\Weather\Models\WeatherLocation;
use App\Domains\Weather\Notifications\WeatherAlertsRaised;
use App\Domains\Weather\Services\MetNorwayClient;
use App\Domains\Weather\Services\NasaPowerClient;
use App\Domains\Weather\Services\WeatherAlerts;
use App\Domains\Weather\Services\WeatherSnapshot;
use App\Domains\Weather\Services\WeatherSync;
use App\Domains\Weather\Support\Agro;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class WeatherTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $owner;

    private User $manager;

    private User $worker;

    private User $doctor;

    private LandUnit $block;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        CarbonImmutable::setTestNow('2026-12-17 06:00:00');
        $this->organization = Organization::factory()->create();
        $this->farm = $this->farmFor($this->organization, ['name' => 'مزرعة الوادي', 'timezone' => 'Asia/Aden', 'elevation_m' => 2200]);
        DB::update('UPDATE farms SET location = ST_SetSRID(ST_MakePoint(44.2071, 15.3547), 4326) WHERE id = ?', [$this->farm->id]);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner, ['locale' => 'ar']);
        $this->manager = $this->memberOf($this->organization, Role::FarmManager, ['locale' => 'en']);
        $this->worker = $this->memberOf($this->organization, Role::Supervisor);
        $this->doctor = $this->memberOf($this->organization, Role::AgriDoctor);
        foreach ([$this->worker, $this->doctor] as $member) {
            $this->farm->users()->attach($member->id, ['id' => (string) str()->uuid7()]);
        }

        tenancy()->initialize($this->organization);
        $this->block = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'قطعة المانجو']);
        DB::update('UPDATE land_units SET area_m2 = 1000 WHERE id = ?', [$this->block->id]);
        foreach (range(1, 4) as $i) {
            Plant::query()->create(['farm_id' => $this->farm->id, 'land_unit_id' => $this->block->id, 'crop_id' => $this->crop('mango')->id, 'tag_code' => "M-{$i}"]);
        }
        $potatoes = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'قطعة البطاطس']);
        Plant::query()->create(['farm_id' => $this->farm->id, 'land_unit_id' => $potatoes->id, 'crop_id' => $this->crop('potato')->id, 'tag_code' => 'P-1']);
        tenancy()->end();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function crop(string $code): Crop
    {
        return Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->firstOrFail();
    }

    /**
     * A MET Norway "complete" response: hourly steps from now, then 6-hour steps.
     *
     * @param  callable(int): array<string, float>  $hour  details for hour $i
     */
    private static function metResponse(int $hourly, int $sixHourly, callable $hour): array
    {
        $start = CarbonImmutable::now()->startOfHour()->utc();
        $series = [];
        for ($i = 0; $i < $hourly + $sixHourly; $i++) {
            $offset = $i < $hourly ? $i : $hourly + ($i - $hourly) * 6;
            $d = $hour($offset);
            $next = ['summary' => ['symbol_code' => $d['symbol'] ?? 'clearsky_day'], 'details' => ['precipitation_amount' => $d['rain'] ?? 0.0]];
            $series[] = [
                'time' => $start->addHours($offset)->format('Y-m-d\TH:i:s\Z'),
                'data' => [
                    'instant' => ['details' => [
                        'air_temperature' => $d['temp'] ?? 20.0, 'relative_humidity' => $d['rh'] ?? 50.0, 'dew_point_temperature' => 5.0,
                        'wind_speed' => $d['wind'] ?? 2.0, 'wind_speed_of_gust' => $d['gust'] ?? 4.0, 'wind_from_direction' => 90.0,
                        'cloud_area_fraction' => 10.0,
                    ]],
                    ...($i < $hourly ? ['next_1_hours' => $next, 'next_6_hours' => $next] : ['next_6_hours' => $next]),
                ],
            ];
        }

        return ['type' => 'Feature', 'geometry' => ['type' => 'Point', 'coordinates' => [44.21, 15.35, 2250]], 'properties' => ['timeseries' => $series]];
    }

    private function fakeMet(callable $hour, int $hourly = 72, int $sixHourly = 28): void
    {
        Http::fake([
            'api.met.no/*' => Http::response(self::metResponse($hourly, $sixHourly, $hour), 200, [
                'Expires' => now()->addMinutes(30)->toRfc7231String(), 'Last-Modified' => 'Wed, 17 Dec 2026 05:00:00 GMT',
            ]),
        ]);
    }

    private function location(): WeatherLocation
    {
        return app(WeatherSync::class)->locationFor($this->farm->fresh());
    }

    #[Test]
    public function et0_matches_the_fao_56_worked_examples(): void
    {
        // FAO-56 example 18: Brussels (50°48'N), 6 July: Ra = 41.09 MJ/m²/day.
        $this->assertEqualsWithDelta(41.09, Agro::extraterrestrialRadiation(50.8, 187), 0.05);
        // FAO-56 example 18: Brussels, 6 July: ET0 = 3.9 mm/day (ea 1.409 kPa ≈ 70.6 % mean humidity).
        $this->assertEqualsWithDelta(3.9, Agro::et0(12.3, 21.5, 70.55, 2.078, 22.07, 100, 50.8, 187), 0.1);
        // Wind at 10 m to 2 m.
        $this->assertEqualsWithDelta(2.078, Agro::windAt2m(2.778), 0.01);
        $this->assertSame(0.0, Agro::degreeDays(2, 8, 10));
        $this->assertSame(10.0, Agro::degreeDays(15, 25, 10));
    }

    #[Test]
    public function spray_hours_need_light_wind_no_rain_soon_and_no_strong_heat(): void
    {
        $this->assertSame(SprayRating::Good, Agro::sprayRating(24, 2.5, 55, 0, 0));
        $this->assertSame(SprayRating::Marginal, Agro::sprayRating(24, 2.5, 55, 1.2, 0));
        $this->assertSame(SprayRating::Marginal, Agro::sprayRating(24, 0.3, 55, 0, 0));
        $this->assertSame(SprayRating::Poor, Agro::sprayRating(24, 2.5, 55, 1.2, 1.2));
        $this->assertSame(SprayRating::Poor, Agro::sprayRating(24, 7, 55, 0, 0));
        $this->assertSame(SprayRating::Poor, Agro::sprayRating(37, 2, 30, 0, 0));
    }

    #[Test]
    public function nearby_farms_share_one_rounded_location(): void
    {
        $location = $this->location();
        $this->assertSame('15.3500', $location->latitude);
        $this->assertSame('44.2100', $location->longitude);
        $this->assertSame('Asia/Aden', $location->timezone);

        $neighbour = $this->farmFor($this->organization);
        DB::update('UPDATE farms SET location = ST_SetSRID(ST_MakePoint(44.2112, 15.3489), 4326) WHERE id = ?', [$neighbour->id]);
        $this->assertSame($location->id, app(WeatherSync::class)->locationFor($neighbour->fresh())->id);
        $this->assertSame($location->id, $neighbour->fresh()->weather_location_id);

        // A farm with no point uses the middle of its areas; with neither, it has no weather.
        $drawn = $this->farmFor($this->organization);
        DB::table('land_units')->insert(['id' => (string) str()->uuid7(), 'organization_id' => $this->organization->id, 'farm_id' => $drawn->id, 'type' => 'field', 'name' => 'F',
            'geometry' => DB::raw("ST_GeomFromText('POLYGON((45.0 14.0, 45.02 14.0, 45.02 14.02, 45.0 14.02, 45.0 14.0))', 4326)"), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('14.0100', app(WeatherSync::class)->locationFor($drawn)->latitude);
        $this->assertNull(app(WeatherSync::class)->locationFor($this->farmFor($this->organization)));
    }

    #[Test]
    public function the_forecast_is_downloaded_with_an_identifying_user_agent_and_cached(): void
    {
        config(['weather.contact' => 'ops@example.test']);
        $this->fakeMet(fn (int $i) => ['temp' => 15 + ($i % 24) / 2, 'rain' => $i === 30 ? 2.5 : 0.0, 'symbol' => $i === 30 ? 'rain' : 'fair_day']);
        $location = $this->location();

        $this->assertTrue(app(WeatherSync::class)->refreshForecast($location));
        Http::assertSent(fn (Request $r) => str_contains($r->header('User-Agent')[0], 'ops@example.test')
            && $r['lat'] == 15.35 && $r['lon'] == 44.21 && $r['altitude'] == 2200);
        $this->assertSame(72 + 28, WeatherHour::query()->where('weather_location_id', $location->id)->count());
        $this->assertSame(6, WeatherHour::query()->where('weather_location_id', $location->id)->where('period_hours', 6)->value('period_hours'));
        $location->refresh();
        $this->assertSame('Wed, 17 Dec 2026 05:00:00 GMT', $location->forecast_last_modified);
        $this->assertTrue($location->forecast_expires_at->isFuture());

        // Days are worked out in the farm's time zone, with ET0 from the estimated sunshine.
        $tomorrow = WeatherDay::query()->where('weather_location_id', $location->id)->where('date', '2026-12-18')->first();
        $this->assertSame(WeatherDay::SOURCE_FORECAST, $tomorrow->source);
        $this->assertSame(15.0, $tomorrow->tmin_c);
        $this->assertSame(26.5, $tomorrow->tmax_c);
        $this->assertGreaterThan(1.0, $tomorrow->et0_mm);
        $this->assertLessThan(8.0, $tomorrow->et0_mm);

        // Not asked again before it expires.
        $this->assertFalse(app(WeatherSync::class)->refreshForecast($location));
        Http::assertSentCount(1);
    }

    #[Test]
    public function measured_days_come_from_nasa_power_and_are_not_replaced_by_the_forecast(): void
    {
        Http::fake(['power.larc.nasa.gov/*' => Http::response(['properties' => ['parameter' => [
            'T2M_MIN' => ['20261214' => 8.1, '20261215' => 9.0, '20261216' => -999],
            'T2M_MAX' => ['20261214' => 24.2, '20261215' => 25.0, '20261216' => -999],
            'T2M' => ['20261214' => 16.0, '20261215' => 17.0, '20261216' => -999],
            'RH2M' => ['20261214' => 40.0, '20261215' => 42.0, '20261216' => -999],
            'PRECTOTCORR' => ['20261214' => 0.0, '20261215' => 3.4, '20261216' => -999],
            'WS2M' => ['20261214' => 2.1, '20261215' => 1.9, '20261216' => -999],
            'ALLSKY_SFC_SW_DWN' => ['20261214' => 19.5, '20261215' => -999, '20261216' => -999],
        ]]])]);
        $location = $this->location();

        $this->assertSame(2, app(WeatherSync::class)->refreshHistory($location));
        Http::assertSent(fn (Request $r) => $r['community'] === 'AG' && str_contains($r['parameters'], 'ALLSKY_SFC_SW_DWN') && $r['end'] === '20261216');
        $day = WeatherDay::query()->where('weather_location_id', $location->id)->where('date', '2026-12-15')->first();
        $this->assertSame(WeatherDay::SOURCE_POWER, $day->source);
        $this->assertSame(3.4, $day->precip_mm);
        $this->assertNull($day->solar_mj);
        $this->assertNotNull($day->et0_mm);
        $this->assertSame('2026-12-15', $location->fresh()->history_through->toDateString());

        // Forecast hours for a measured day leave the measured values alone.
        WeatherHour::query()->insert(['weather_location_id' => $location->id, 'time' => '2026-12-15 09:00:00', 'temp_c' => 40, 'period_hours' => 6]);
        app(WeatherSync::class)->rebuildForecastDays($location, collect(['2026-12-15']));
        $this->assertSame(25.0, WeatherDay::query()->where('weather_location_id', $location->id)->where('date', '2026-12-15')->value('tmax_c'));
    }

    #[Test]
    public function frost_alerts_use_each_crops_limits_and_reach_managers_once(): void
    {
        Notification::fake();
        // Tomorrow night drops to 1 °C: below mango's limit (2 °C), above potato's (0 °C).
        $this->fakeMet(fn (int $i) => ['temp' => $i >= 18 && $i <= 22 ? 1.0 : 18.0]);
        $location = $this->location();
        app(WeatherSync::class)->refreshForecast($location);

        $new = app(WeatherAlerts::class)->evaluate($this->farm->fresh());
        $this->assertCount(1, $new);
        $alert = $new->first();
        $this->assertSame(WeatherAlertKind::Frost, $alert->kind);
        $this->assertSame($this->crop('mango')->id, $alert->crop_id);
        $this->assertSame(1.0, $alert->value);
        $this->assertSame(2.0, $alert->threshold);
        $this->assertSame('2026-12-18', $alert->local_date->toDateString());

        Notification::assertSentTo([$this->owner, $this->manager], WeatherAlertsRaised::class);
        Notification::assertNotSentTo([$this->worker, $this->doctor], WeatherAlertsRaised::class);

        // The next download of the same forecast doesn't repeat it.
        $this->assertCount(0, app(WeatherAlerts::class)->evaluate($this->farm->fresh()));
        Notification::assertSentToTimes($this->owner, WeatherAlertsRaised::class, 1);

        // A farm manager lowers mango's limit; a colder night for potatoes still alerts for them.
        tenancy()->initialize($this->organization);
        FarmWeatherSetting::query()->create(['farm_id' => $this->farm->id, 'crop_id' => $this->crop('potato')->id, 'values' => ['frost_c' => 3]]);
        tenancy()->end();
        $this->assertSame($this->crop('potato')->id, app(WeatherAlerts::class)->evaluate($this->farm->fresh())->first()->crop_id);
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_alert_reads_in_each_persons_language(string $locale): void
    {
        $this->fakeMet(fn (int $i) => ['temp' => 18.0, 'gust' => $i === 10 ? 20.0 : 4.0]);
        app(WeatherSync::class)->refreshForecast($this->location());
        $alert = app(WeatherAlerts::class)->evaluate($this->farm->fresh())->firstWhere('crop_id', $this->crop('mango')->id);

        $user = $locale === 'ar' ? $this->owner : $this->manager;
        $message = (new WeatherAlertsRaised($this->farm->id, [$alert->id]))->toDatabase($user);
        $this->assertStringContainsString(trans('enums.weather_alert_kind.wind', [], $locale), $message['title']);
        $this->assertStringContainsString('72', $message['body']);   // 20 m/s = 72 km/h
        $this->assertStringContainsString('43.2', $message['body']); // limit 12 m/s
        $this->assertStringContainsString(route('farms.weather', $this->farm->id), json_encode($message['actions'], JSON_UNESCAPED_SLASHES));
    }

    #[Test]
    public function long_wet_spells_warn_doctors_of_disease_risk(): void
    {
        Notification::fake();
        $this->fakeMet(fn (int $i) => ['temp' => 18.0, 'rh' => $i >= 5 && $i < 17 ? 95.0 : 60.0]);
        app(WeatherSync::class)->refreshForecast($this->location());

        $new = app(WeatherAlerts::class)->evaluate($this->farm->fresh());
        $this->assertSame([WeatherAlertKind::DiseaseRisk], $new->pluck('kind')->unique()->values()->all());
        $this->assertSame(12.0, $new->first()->value);
        Notification::assertSentTo($this->doctor, WeatherAlertsRaised::class, fn (WeatherAlertsRaised $n) => count($n->alertIds) === 2);
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_weather_page_shows_the_outlook(string $locale): void
    {
        $this->fakeMet(fn (int $i) => ['temp' => 12 + ($i % 24) / 2, 'wind' => 2.0, 'rh' => 55.0]);
        app(WeatherSync::class)->refreshForecast($this->location());
        tenancy()->initialize($this->organization);
        Season::query()->create(['farm_id' => $this->farm->id, 'name' => 'شتاء 2026', 'starts_on' => '2026-12-01', 'ends_on' => '2027-03-31']);
        tenancy()->end();

        $this->actingAs($this->owner)->get("/farms/{$this->farm->id}/weather?lang={$locale}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Weather/Show')
                ->where('translations.weather.heading', trans('web.weather.heading', [], $locale))
                ->where('location.latitude', 15.35)
                ->where('days.0.date', '2026-12-17')
                ->has('hours', 48)
                ->where('hours.0.spray', 'good')
                ->where('degree_days.0.season', 'شتاء 2026')
                ->where('degree_days.0.base', fn ($b) => in_array($b, [12, 7], false))
                ->has('water', 2)
                ->where('water.0.land_unit.name', 'قطعة البطاطس')
                ->where('water.1.plants', 4)
                ->where('water.1.today.litres', fn ($l) => $l > 0)
                ->where('settings.crops.0.values.frost_c', fn ($v) => $v !== null)
                ->where('urls.report', route('farms.weather.report', $this->farm)));
    }

    #[Test]
    public function only_managers_change_the_farms_values(): void
    {
        $url = "/farms/{$this->farm->id}/weather/settings";
        $mango = $this->crop('mango')->id;

        $this->actingAs($this->worker)->putJson($url, ['crop_id' => $mango, 'values' => ['frost_c' => 3]])->assertForbidden();
        $this->actingAs($this->worker)->get("/farms/{$this->farm->id}/weather")->assertInertia(fn (Assert $page) => $page->where('settings', null));

        $this->actingAs($this->manager)->putJson($url, ['crop_id' => $mango, 'values' => ['frost_c' => 99]])->assertUnprocessable()->assertJsonValidationErrors('frost_c');
        $this->actingAs($this->manager)->putJson($url, ['crop_id' => $mango, 'values' => ['frost_c' => 3, 'heat_c' => 44, 'kc_mid' => '']])
            ->assertOk()->assertJsonPath('crops.0.changed', fn ($c) => true);
        $setting = FarmWeatherSetting::query()->withoutGlobalScopes()->where('crop_id', $mango)->first();
        $this->assertSame(['frost_c' => 3], $setting->values); // 44 °C is mango's default, so it isn't stored

        // Back to the defaults removes the farm's row.
        $this->actingAs($this->manager)->putJson($url, ['crop_id' => $mango, 'values' => ['frost_c' => '']])->assertOk();
        $this->assertFalse(FarmWeatherSetting::query()->withoutGlobalScopes()->where('crop_id', $mango)->exists());
    }

    #[Test]
    public function records_keep_the_weather_at_the_time(): void
    {
        $this->fakeMet(fn (int $i) => ['temp' => 10 + $i, 'wind' => 3.0]);
        app(WeatherSync::class)->refreshForecast($this->location());
        $farm = $this->farm->fresh();

        $snapshot = app(WeatherSnapshot::class)->at($farm, now()->addHours(2)->addMinutes(10));
        $this->assertSame('forecast_hour', $snapshot['source']);
        $this->assertSame(12.0, $snapshot['temp_c']);

        $day = app(WeatherSnapshot::class)->at($farm, CarbonImmutable::parse('2026-12-18'), true);
        $this->assertSame('forecast_day', $day['source']);
        $this->assertSame('2026-12-18', $day['date']);

        $this->assertNull(app(WeatherSnapshot::class)->at($farm, CarbonImmutable::parse('2025-01-01'), true));
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_weather_report_sums_each_month(string $locale): void
    {
        $location = $this->location();
        foreach (['2026-11-30' => [10, 20, 4.0], '2026-12-01' => [12, 24, 0.0], '2026-12-02' => [14, 26, 6.5]] as $date => [$min, $max, $rain]) {
            WeatherDay::query()->insert(['weather_location_id' => $location->id, 'date' => $date, 'source' => 'power', 'tmin_c' => $min, 'tmax_c' => $max, 'precip_mm' => $rain, 'et0_mm' => 4]);
        }

        $this->actingAs($this->owner)->get("/farms/{$this->farm->id}/weather/report?from=2026-11-01&to=2026-12-31&lang={$locale}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Weather/Report')
                ->where('translations.weather_report.heading', trans('web.weather_report.heading', [], $locale))
                ->has('report.months', 2)
                ->where('report.months.1.month', '2026-12')
                ->where('report.months.1.rain', 6.5)
                ->where('report.months.1.rainy_days', 1)
                ->where('report.totals.rain', 10.5)
                ->where('report.totals.et0', 12)
                // Degree days: mango (base 12 °C) 3 + 6 + 8, potato (base 7 °C) 8 + 11 + 13.
                ->where('report.crops', fn ($crops) => collect($crops)->firstWhere('crop.code', 'mango')['total'] == 17
                    && collect($crops)->firstWhere('crop.code', 'potato')['total'] == 32)
                ->has('report.areas', 2));
    }

    #[Test]
    public function the_forecast_command_updates_every_farm_and_raises_alerts(): void
    {
        Notification::fake();
        $this->fakeMet(fn (int $i) => ['temp' => $i === 40 ? 46.0 : 20.0]);

        $this->artisan('weather:forecast')->assertSuccessful();
        $this->assertSame(1, WeatherLocation::query()->count());
        $this->assertTrue(WeatherAlert::query()->withoutGlobalScopes()->where('kind', 'heat')->exists());
        Notification::assertSentTo($this->owner, WeatherAlertsRaised::class);
    }

    #[Test]
    public function the_met_client_reads_six_hour_steps_and_not_modified_answers(): void
    {
        Http::fake(['api.met.no/*' => Http::sequence()
            ->push(self::metResponse(1, 1, fn (int $i) => ['rain' => 3.0, 'symbol' => 'rain']), 200, ['Expires' => 'Thu, 17 Dec 2026 07:00:00 GMT'])
            ->push('', 304, ['Expires' => 'Thu, 17 Dec 2026 08:00:00 GMT'])]);
        $client = new MetNorwayClient;

        $forecast = $client->forecast(15.35, 44.21, null, null);
        $this->assertCount(2, $forecast->hours);
        $this->assertSame(6, $forecast->hours[1]['period_hours']);
        $this->assertSame(3.0, $forecast->hours[1]['precip_mm']);
        $this->assertSame(2250.0, $forecast->elevation);

        $again = $client->forecast(15.35, 44.21, null, 'Wed, 17 Dec 2026 05:00:00 GMT');
        $this->assertSame([], $again->hours);
        $this->assertSame('2026-12-17 08:00:00', $again->expiresAt->toDateTimeString());
        Http::assertSent(fn (Request $r) => $r->hasHeader('If-Modified-Since'));
    }

    #[Test]
    public function the_power_client_skips_days_without_temperatures(): void
    {
        Http::fake(['power.larc.nasa.gov/*' => Http::response(['properties' => ['parameter' => [
            'T2M_MIN' => ['20261201' => 5.0, '20261202' => -999.0], 'T2M_MAX' => ['20261201' => 20.0, '20261202' => -999.0],
        ]]])]);
        $days = (new NasaPowerClient)->daily(15.35, 44.21, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-02'));
        $this->assertSame(['2026-12-01'], array_keys($days));
        $this->assertNull($days['2026-12-01']['solar_mj']);
    }
}

<?php

namespace Tests\Feature\Calendar;

use App\Domains\Access\Enums\Role;
use App\Domains\Calendar\Enums\CalendarMode;
use App\Domains\Calendar\Enums\CalendarReference;
use App\Domains\Calendar\Models\CropCalendar;
use App\Domains\Calendar\Models\CropCalendarStage;
use App\Domains\Calendar\Models\StageObservation;
use App\Domains\Calendar\Notifications\StageOffCalendar;
use App\Domains\Calendar\Services\CropCalendars;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\GrowthStage;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Org\Resources\CropCalendarResource\Pages\CreateCropCalendar;
use App\Filament\Org\Resources\CropCalendarResource\Pages\ListCropCalendars;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class CropCalendarTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $owner;

    private User $manager;

    private User $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create(['default_locale' => 'ar']);
        $this->farm = $this->farmFor($this->organization);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner, ['locale' => 'ar']);
        $this->manager = $this->memberOf($this->organization, Role::FarmManager, ['locale' => 'en']);
        $this->worker = $this->memberOf($this->organization, Role::Supervisor);
        foreach ([$this->manager, $this->worker] as $user) {
            $this->farm->users()->attach($user->id, ['id' => (string) Str::uuid7()]);
        }
    }

    private function crop(string $code): Crop
    {
        return Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->firstOrFail();
    }

    private function stage(string $crop, string $bbch): GrowthStage
    {
        return GrowthStage::query()->where('crop_id', $this->crop($crop)->id)->where('bbch_code', $bbch)->firstOrFail();
    }

    /** @return list<string> */
    private function plantTomatoes(int $count, int $daysAgo): array
    {
        $this->actingAs($this->owner);

        return collect(range(1, $count))->map(fn ($i) => $this->postJson("/farms/{$this->farm->id}/plants", [
            'longitude' => 44.2 + $i / 10000, 'latitude' => 15.35, 'crop_id' => $this->crop('tomato')->id,
            'planted_at' => now()->subDays($daysAgo)->toDateString(),
        ])->assertCreated()->json('plant.id'))->all();
    }

    private function record(User $user, array $plants, string $bbch): TestResponse
    {
        return $this->actingAs($user)->postJson("/farms/{$this->farm->id}/stage-observations", [
            'plant_ids' => $plants, 'growth_stage_id' => $this->stage('tomato', $bbch)->id, 'observed_on' => now()->toDateString(),
        ]);
    }

    private function enterPanel(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('org'));
        Filament::setTenant($this->organization);
        tenancy()->initialize($this->organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);
    }

    #[Test]
    public function the_platform_calendars_are_seeded_in_days(): void
    {
        $calendars = CropCalendar::query()->withoutGlobalScopes()->whereNull('organization_id')->with('stages')->get();
        $this->assertCount(18, $calendars->whereNull('crop_variety_id'));
        // Varieties that ripen at another time have their own; citrus that ripens in the next year counts in months.
        $this->assertCount(5, $calendars->whereNotNull('crop_variety_id'));
        $calendars = $calendars->whereNull('crop_variety_id');
        $this->assertTrue($calendars->every(fn (CropCalendar $c) => $c->mode === CalendarMode::Days && $c->stages->isNotEmpty()));
        // Annual crops count from planting, perennials from the season start.
        $this->assertSame(CalendarReference::Planting, $calendars->firstWhere('crop_id', $this->crop('tomato')->id)->reference);
        $this->assertSame(CalendarReference::Season, $calendars->firstWhere('crop_id', $this->crop('mango')->id)->reference);
        $this->assertSame(CalendarReference::Cut, $calendars->firstWhere('crop_id', $this->crop('qat')->id)->reference);
    }

    #[Test]
    public function the_most_specific_calendar_is_used(): void
    {
        $tomato = $this->crop('tomato');
        $calendars = app(CropCalendars::class);
        $this->assertNull($calendars->for($this->farm, $tomato->id, null)->organization_id);

        tenancy()->initialize($this->organization);
        $org = CropCalendar::query()->create(['crop_id' => $tomato->id, 'mode' => 'days']);
        $org->stages()->create(['growth_stage_id' => $this->stage('tomato', '1')->id, 'starts_at' => 5, 'ends_at' => 10]);
        $farm = CropCalendar::query()->create(['crop_id' => $tomato->id, 'farm_id' => $this->farm->id, 'mode' => 'months']);
        $farm->stages()->create(['growth_stage_id' => $this->stage('tomato', '1')->id, 'starts_at' => 3, 'ends_at' => 4]);
        $empty = CropCalendar::query()->create(['crop_id' => $tomato->id, 'farm_id' => $this->farmFor($this->organization)->id, 'mode' => 'days']);
        tenancy()->end();

        $this->assertSame($farm->id, $calendars->for($this->farm, $tomato->id, null)->id);
        $this->assertNull($farm->refresh()->reference, 'months calendars have no start date');
        // Another farm without stages of its own falls back to the organization's calendar.
        $this->assertSame($org->id, $calendars->for(Farm::query()->withoutGlobalScopes()->findOrFail($empty->farm_id), $tomato->id, null)->id);
        // Another organization still sees only the platform calendar.
        $other = $this->farmFor(Organization::factory()->create());
        $this->assertNull($calendars->for($other, $tomato->id, null)->organization_id);
    }

    #[Test]
    public function month_windows_are_the_nearest_ones_and_can_cross_the_new_year(): void
    {
        $calendars = app(CropCalendars::class);
        $calendar = new CropCalendar(['mode' => 'months']);
        $stage = new CropCalendarStage(['starts_at' => 11, 'ends_at' => 2]);

        [$from, $to] = $calendars->window($calendar, $stage, CarbonImmutable::parse('2026-01-10'), null);
        $this->assertSame(['2025-11-01', '2026-02-28'], [$from->toDateString(), $to->toDateString()]);
        $this->assertSame(0, $calendars->deviation(CarbonImmutable::parse('2026-01-10'), $from, $to));

        [$from, $to] = $calendars->window($calendar, $stage, CarbonImmutable::parse('2026-03-15'), null);
        $this->assertSame(15, $calendars->deviation(CarbonImmutable::parse('2026-03-15'), $from, $to));
    }

    #[Test]
    public function stages_far_off_the_calendar_alert_owners_and_farm_managers_only(): void
    {
        Notification::fake();
        $plants = $this->plantTomatoes(3, 60);

        // Flowering (BBCH 6) is expected on days 40 to 60: on time, no alert.
        $this->record($this->worker, $plants, '6')->assertCreated()->assertJsonPath('observation.deviation_days', 0);
        Notification::assertNothingSent();

        // Leaves (BBCH 1, days 7 to 21) seen on day 60 is 39 days late.
        $this->record($this->worker, $plants, '1')->assertCreated()
            ->assertJsonPath('observation.deviation_days', 39)
            ->assertJsonPath('observation.plant_count', 3)
            ->assertJsonPath('observation.expected_to', now()->subDays(39)->toDateString());
        Notification::assertSentTo([$this->owner, $this->manager], StageOffCalendar::class);
        Notification::assertNotSentTo($this->worker, StageOffCalendar::class);

        // The organization can widen the tolerance.
        $this->organization->setAttribute('stage_alert_days', 45);
        $this->organization->save();
        Notification::fake();
        $this->record($this->worker, $plants, '1')->assertCreated();
        Notification::assertNothingSent();
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_alert_is_written_in_each_members_language(string $locale): void
    {
        $this->owner->update(['locale' => $locale]);
        $plants = $this->plantTomatoes(2, 60);
        $this->record($this->worker, $plants, '1')->assertCreated();

        $data = $this->owner->notifications()->firstOrFail()->data;
        $this->assertStringContainsString('39', $data['title']);
        $this->assertStringContainsString($locale === 'ar' ? 'متأخر' : 'behind', $data['title']);
    }

    #[Test]
    public function stages_must_belong_to_the_crop_and_viewers_cannot_record(): void
    {
        $plants = $this->plantTomatoes(1, 10);
        $this->actingAs($this->worker)->postJson("/farms/{$this->farm->id}/stage-observations", [
            'plant_ids' => $plants, 'growth_stage_id' => $this->stage('mango', '1')->id, 'observed_on' => now()->toDateString(),
        ])->assertUnprocessable()->assertJsonValidationErrors('growth_stage_id');

        $viewer = $this->memberOf($this->organization, Role::Viewer);
        $this->record($viewer, $plants, '1')->assertForbidden();

        // Without a planting date there is nothing to compare with.
        $this->actingAs($this->owner);
        $undated = $this->postJson("/farms/{$this->farm->id}/plants", ['longitude' => 44.3, 'latitude' => 15.35, 'crop_id' => $this->crop('tomato')->id])->json('plant.id');
        $this->record($this->worker, [$undated], '1')->assertCreated()->assertJsonPath('observation.deviation_days', null);
        $this->assertSame(1, StageObservation::query()->withoutGlobalScopes()->count());
    }

    #[Test]
    public function the_plant_panel_shows_the_stage_expected_now(): void
    {
        $plants = $this->plantTomatoes(1, 45);
        $response = $this->actingAs($this->worker)->getJson("/farms/{$this->farm->id}/plants/{$plants[0]}/panel")->assertOk();
        // Day 45 of tomatoes: inflorescence (days 30 to 45) and flowering (40 to 60).
        $this->assertCount(2, $response->json('plant.growth.expected'));
    }

    #[Test]
    public function farm_managers_set_their_farms_calendar_and_owners_set_the_alert(): void
    {
        $this->enterPanel($this->manager);
        $tomato = $this->crop('tomato');
        // Farm managers cannot change the organization's calendars.
        Livewire::test(CreateCropCalendar::class)
            ->fillForm(['crop_id' => $tomato->id, 'farm_id' => null, 'mode' => 'months'])
            ->call('create')->assertHasFormErrors(['farm_id']);

        Livewire::test(CreateCropCalendar::class)
            ->fillForm(['crop_id' => $tomato->id, 'farm_id' => $this->farm->id, 'mode' => 'months', 'stages' => [
                ['growth_stage_id' => $this->stage('tomato', '6')->id, 'starts_at' => 3, 'ends_at' => 4],
            ]])
            ->call('create')->assertHasNoFormErrors();
        $calendar = CropCalendar::query()->where('farm_id', $this->farm->id)->with('stages')->firstOrFail();
        $this->assertSame(CalendarMode::Months, $calendar->mode);
        $this->assertCount(1, $calendar->stages);

        // A month outside 1-12 is refused.
        Livewire::test(CreateCropCalendar::class)
            ->fillForm(['crop_id' => $this->crop('potato')->id, 'farm_id' => $this->farm->id, 'mode' => 'months', 'stages' => [
                ['growth_stage_id' => $this->stage('potato', '1')->id, 'starts_at' => 3, 'ends_at' => 13],
            ]])
            ->call('create')->assertHasFormErrors();

        // Copying the platform calendar to the farm keeps its stages.
        $platform = CropCalendar::query()->whereNull('organization_id')->where('crop_id', $this->crop('mango')->id)->firstOrFail();
        Livewire::test(ListCropCalendars::class)->callTableAction('copy', $platform, ['farm_id' => $this->farm->id]);
        $copy = CropCalendar::query()->where('farm_id', $this->farm->id)->where('crop_id', $platform->crop_id)->firstOrFail();
        $this->assertSame($platform->stages()->count(), $copy->stages()->count());

        // Only owners (catalogue managers) see the alert setting.
        Livewire::test(ListCropCalendars::class)->assertActionHidden('alerts');
        $this->enterPanel($this->owner);
        Livewire::test(ListCropCalendars::class)->callAction('alerts', ['stage_alert_days' => 21])->assertHasNoActionErrors();
        $this->assertSame(21, app(CropCalendars::class)->alertDays($this->organization->id));

        $this->actingAs($this->worker)->get("/org/{$this->organization->slug}/crop-calendars/create")->assertForbidden();
        $this->actingAs($this->worker)->get("/org/{$this->organization->slug}/crop-calendars")->assertOk();
    }
}

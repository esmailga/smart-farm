<?php

namespace Tests\Feature\Plans;

use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Blueprints\Models\PlanBlueprint;
use App\Domains\Blueprints\Models\PlanBlueprintLine;
use App\Domains\Blueprints\Services\PlanStarter;
use App\Domains\Calendar\Enums\CalendarMode;
use App\Domains\Calendar\Enums\CalendarReference;
use App\Domains\Calendar\Models\CropCalendar;
use App\Domains\Calendar\Models\CropCalendarStage;
use App\Domains\Calendar\Services\CropCalendars;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\CropVariety;
use App\Domains\Catalogue\Models\GrowthStage;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Admin\Resources\FertilizationBlueprintResource\Pages\EditFertilizationBlueprint;
use App\Filament\Admin\Resources\IrrigationBlueprintResource\Pages\EditIrrigationBlueprint;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\CropCalendarSeeder;
use Database\Seeders\PlanBlueprintSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The plans and calendars the platform starts with for each crop. */
class ResearchedPlansTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
    }

    private function crop(string $code): Crop
    {
        return Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->firstOrFail();
    }

    private function calendar(string $crop, ?string $variety = null): CropCalendar
    {
        $id = $this->crop($crop)->id;

        return CropCalendar::query()->withoutGlobalScopes()->whereNull('organization_id')->where('crop_id', $id)
            ->where('crop_variety_id', $variety ? CropVariety::query()->withoutGlobalScopes()->where('crop_id', $id)->where('code', $variety)->value('id') : null)->firstOrFail();
    }

    /** @return array<string, array{0: int, 1: int}> */
    private function days(CropCalendar $calendar): array
    {
        return $calendar->stages()->with('stage')->get()->mapWithKeys(fn (CropCalendarStage $s) => [$s->stage->bbch_code => [$s->starts_at, $s->ends_at]])->all();
    }

    #[Test]
    public function every_crop_gets_plans_that_clients_can_start_from(): void
    {
        $this->seed(PlanBlueprintSeeder::class);
        $plans = PlanBlueprint::query()->with(['lines', 'crop'])->get();
        $codes = array_keys(CropCalendarSeeder::CALENDARS);
        $of = fn (BlueprintKind $kind) => $plans->where('kind', $kind)->map(fn (PlanBlueprint $p) => $p->crop->code)->sort()->values()->all();
        $this->assertSame(collect($codes)->sort()->values()->all(), $of(BlueprintKind::Irrigation));
        $this->assertSame(collect($codes)->diff(['qat'])->sort()->values()->all(), $of(BlueprintKind::Fertilization), 'no published rate for qat');

        foreach ($plans as $plan) {
            $this->assertTrue($plan->is_active);
            $this->assertStringContainsString('agronomist should check', $plan->getTranslation('notes', 'en', false));
            $this->assertNotEmpty($plan->getTranslation('name', 'ar', false));
            $this->assertNotEmpty($plan->getTranslation('notes', 'en', false));
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $plan->getTranslation('notes', 'ar', false));
            $this->assertNotEmpty($plan->lines);
        }

        // A plan an admin changed or removed is left alone.
        $plans->firstWhere('kind', BlueprintKind::Irrigation)->delete();
        $plans->firstWhere('kind', BlueprintKind::Fertilization)->update(['is_active' => false]);
        $this->seed(PlanBlueprintSeeder::class);
        $this->assertSame($plans->count() - 1, PlanBlueprint::query()->count());
        $this->assertSame(1, PlanBlueprint::query()->where('is_active', false)->count());
    }

    #[Test]
    public function a_season_of_a_plan_adds_up_to_the_guides_total(): void
    {
        $this->seed(PlanBlueprintSeeder::class);
        // crop => [N, P2O5, K2O] in kg/ha, or g per plant for banana
        foreach (['tomato' => [200, 250, 250], 'eggplant' => [200, 150, 100], 'chili' => [120, 80, 80], 'cucumber' => [100, 100, 200], 'zucchini' => [168, 134, 134],
            'potato' => [120, 240, 120], 'onion' => [100, 150, 75], 'grape' => [120, 60, 240], 'banana' => [200, 30, 300]] as $code => $expected) {
            $total = ['Urea' => 0.0, 'Triple' => 0.0, 'Potassium' => 0.0];
            $plan = PlanBlueprint::query()->where('kind', BlueprintKind::Fertilization)->where('crop_id', $this->crop($code)->id)->firstOrFail();
            $windows = $this->days($this->calendar($code));
            $plan->lines()->with('stage')->get()->each(function (PlanBlueprintLine $line) use (&$total, $windows): void {
                [$from, $to] = $windows[$line->stage->bbch_code];
                $times = $line->every_days ? intdiv($to - $from, $line->every_days) + 1 : 1;
                $total[explode(' ', $line->getTranslation('product', 'en'))[0]] += (float) $line->quantity * $times;
            });
            $got = [$total['Urea'] * .46, $total['Triple'] * .46, $total['Potassium'] * .5];
            foreach ($expected as $i => $amount) {
                $this->assertEqualsWithDelta($amount, $got[$i], $amount * .05, "{$code} nutrient {$i}");
            }
        }
    }

    #[Test]
    public function a_client_can_start_each_plan(): void
    {
        $this->seed(PlanBlueprintSeeder::class);
        $organization = Organization::factory()->create(['default_locale' => 'ar']);
        $farm = $this->farmFor($organization);
        tenancy()->initialize($organization);
        foreach (PlanBlueprint::query()->with('crop')->get() as $blueprint) {
            $unit = LandUnit::query()->create(['farm_id' => $farm->id, 'type' => 'block', 'name' => $blueprint->id, 'crop_id' => $blueprint->crop_id, 'planted_on' => today()->subDays(400)]);
            $unit->forceFill(['area_m2' => 10000])->saveQuietly();
            $plan = app(PlanStarter::class)->start($blueprint, $farm);
            $this->assertSame($blueprint->lines()->count(), $plan->lines()->count());
            if ($plan instanceof FertilizationPlan && $blueprint->crop->code === 'tomato') {
                $this->assertSame(407.6, (float) $plan->lines()->first()->amounts()->first()->quantity);
            }
        }
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_admin_can_open_and_save_the_plans(string $locale): void
    {
        $this->seed(PlanBlueprintSeeder::class);
        app()->setLocale($locale);
        $this->actingAs(User::factory()->platformAdmin()->create(['locale' => $locale]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        foreach ([EditFertilizationBlueprint::class => BlueprintKind::Fertilization, EditIrrigationBlueprint::class => BlueprintKind::Irrigation] as $page => $kind) {
            $plan = PlanBlueprint::query()->where('kind', $kind)->where('crop_id', $this->crop('coffee')->id)->firstOrFail();
            Livewire::test($page, ['record' => $plan->id])->fillForm(['is_active' => false])->call('save')->assertHasNoFormErrors();
            $this->assertFalse($plan->fresh()->is_active);
        }
    }

    #[Test]
    public function varieties_that_ripen_at_another_time_have_their_own_calendar(): void
    {
        $this->assertSame([210, 270], $this->days($this->calendar('mango', 'keitt'))['8']);
        $navel = $this->calendar('orange', 'washington_navel');
        $this->assertSame(CalendarMode::Months, $navel->mode);
        $ripe = fn (string $on) => app(CropCalendars::class)->expectedOn($navel->load('stages.stage'), CarbonImmutable::parse($on), null)->contains(fn ($s) => $s->stage->bbch_code === '8');
        $this->assertTrue($ripe('2026-12-15'));
        $this->assertTrue($ripe('2027-02-10'));
        $this->assertFalse($ripe('2027-05-10'));
    }

    #[Test]
    public function an_existing_install_gets_the_new_calendars_unless_an_admin_changed_them(): void
    {
        $old = ['0' => [0, 15], '1' => [10, 30], '3' => [20, 50], '4' => [45, 70], '6' => [60, 90], '9' => [300, 365]];
        $write = function (string $crop, array $stages): CropCalendar {
            $calendar = $this->calendar($crop);
            $calendar->stages()->delete();
            $calendar->update(['reference' => CalendarReference::Season]);
            $sort = 0;
            foreach ($stages as $code => [$from, $to]) {
                $calendar->stages()->create(['growth_stage_id' => GrowthStage::query()->where('crop_id', $calendar->crop_id)->where('bbch_code', (string) $code)->value('id'), 'starts_at' => $from, 'ends_at' => $to, 'sort' => $sort++]);
            }

            return $calendar;
        };
        $this->assertSame(CalendarReference::Cut, $this->calendar('qat')->reference);
        $qat = $write('qat', $old);
        $coffee = $write('coffee', ['0' => [0, 30], '1' => [20, 60], '3' => [40, 90], '5' => [60, 90], '6' => [80, 100], '7' => [95, 240], '8' => [220, 300], '9' => [310, 365]]);

        $migration = require database_path('migrations/2026_12_22_230000_add_researched_plans_and_calendars.php');
        $migration->up();
        $this->assertSame(CalendarReference::Cut, $qat->fresh()->reference);
        $this->assertSame([75, 120], $this->days($qat)['4']);
        $this->assertSame([310, 365], $this->days($coffee)['9'], 'the admin moved this stage');
        $this->assertSame(35, PlanBlueprint::query()->count());

        $qat->stages()->first()->update(['ends_at' => 20]);
        $migration->up();
        $this->assertSame([0, 20], $this->days($qat)['0']);
        $this->assertSame(35, PlanBlueprint::query()->count());
    }
}

<?php

namespace Tests\Feature\Plans;

use App\Domains\Access\Enums\Role;
use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Blueprints\Lines\FertilizationLines;
use App\Domains\Blueprints\Models\BlueprintLink;
use App\Domains\Blueprints\Models\PlanBlueprint;
use App\Domains\Blueprints\Services\PlanStarter;
use App\Domains\Calendar\Models\CropCalendar;
use App\Domains\Calendar\Services\StageRecorder;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\GrowthStage;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Models\Season;
use App\Domains\Farms\Support\TreeAge;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Fertilization\Models\FertilizationPlanLine;
use App\Domains\Fertilization\Models\FertilizerApplication;
use App\Domains\Inventory\Models\Harvest;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Irrigation\Models\IrrigationPlan;
use App\Domains\Irrigation\Models\Watering;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Services\TaskBoard;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Admin\Resources\IrrigationBlueprintResource\Pages\CreateIrrigationBlueprint;
use App\Filament\Org\Resources\FertilizationPlanResource\Pages\EditFertilizationPlan;
use App\Http\Presenters\MapPresenter;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * What decides when and how much a plan gives: the trees' age, fertilizer given again every
 * few days, water per square metre, the planting date of a section, and the last cut.
 */
class PlanTimingTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $owner;

    private LandUnit $north;

    private LandUnit $south;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-06-15 09:00:00');
        Carbon::setTestNow('2026-06-15 09:00:00');
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create(['default_locale' => 'en']);
        $this->farm = $this->farmFor($this->organization);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner);
        tenancy()->initialize($this->organization);
        $this->north = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'North']);
        $this->south = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'South']);
    }

    private function crop(string $code): string
    {
        return Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->value('id');
    }

    private function stage(string $crop, string $code): string
    {
        return GrowthStage::query()->where('crop_id', $this->crop($crop))->where('bbch_code', $code)->value('id');
    }

    private function trees(LandUnit $unit, string $crop, int $count, ?string $plantedAt): void
    {
        for ($i = 0; $i < $count; $i++) {
            Plant::query()->create(['farm_id' => $this->farm->id, 'land_unit_id' => $unit->id, 'crop_id' => $this->crop($crop), 'status' => 'healthy', 'planted_at' => $plantedAt]);
        }
    }

    /** @param list<array<string, mixed>> $lines */
    private function start(string $crop, array $lines, BlueprintKind $kind = BlueprintKind::Fertilization): FertilizationPlan|IrrigationPlan
    {
        tenancy()->end();
        $blueprint = PlanBlueprint::query()->create(['kind' => $kind, 'crop_id' => $this->crop($crop), 'name' => ['ar' => 'خطة', 'en' => 'Plan']]);
        foreach ($lines as $i => $line) {
            $blueprint->lines()->create($line + ['sort' => $i] + ($kind === BlueprintKind::Fertilization ? ['product' => ['ar' => 'يوريا', 'en' => 'Urea'], 'method' => 'soil', 'unit' => 'g', 'basis' => 'per_tree'] : ['method' => 'drip']));
        }
        tenancy()->initialize($this->organization);

        return app(PlanStarter::class)->start($blueprint, $this->farm);
    }

    /** @param array<string, mixed> $line */
    private function plan(string $crop, array $line): FertilizationPlanLine
    {
        $item = InventoryItem::query()->create(['type' => 'fertilizer', 'dimension' => 'mass', 'name' => 'Urea', 'default_unit' => 'kg']);
        $plan = FertilizationPlan::query()->create(['farm_id' => $this->farm->id, 'crop_id' => $this->crop($crop), 'name' => 'Plan']);

        return $plan->lines()->create($line + ['item_id' => $item->id, 'method' => 'soil', 'sort' => 0]);
    }

    /** @return array<string, string> section name => amount */
    private function amounts(FertilizationPlanLine $line): array
    {
        return $line->amounts()->with('landUnit')->get()->mapWithKeys(fn ($a) => [$a->landUnit->name => (float) $a->quantity.' '.$a->unit])->sortKeys()->all();
    }

    private function on(string $date): void
    {
        CarbonImmutable::setTestNow($date.' 09:00:00');
        Carbon::setTestNow($date.' 09:00:00');
    }

    private function cut(LandUnit $unit, string $date): Harvest
    {
        return Harvest::query()->create(['farm_id' => $this->farm->id, 'land_unit_id' => $unit->id, 'crop_id' => $this->crop('qat'), 'harvested_on' => $date, 'plant_count' => 0]);
    }

    private function countFromCuts(): void
    {
        $calendar = CropCalendar::query()->withoutGlobalScopes()->whereNull('organization_id')->where('crop_id', $this->crop('qat'))->firstOrFail();
        $calendar->update(['reference' => 'cut']);
        $calendar->stages()->delete();
        $calendar->stages()->create(['growth_stage_id' => $this->stage('qat', '1'), 'starts_at' => 0, 'ends_at' => 20, 'sort' => 0]);
        $calendar->stages()->create(['growth_stage_id' => $this->stage('qat', '3'), 'starts_at' => 21, 'ends_at' => 90, 'sort' => 1]);
    }

    #[Test]
    public function a_year_of_a_trees_life_starts_on_its_planting_day(): void
    {
        $on = CarbonImmutable::parse('2026-06-15');
        $this->assertTrue((new TreeAge(1, 1))->includes('2025-06-16', $on));
        $this->assertFalse((new TreeAge(1, 1))->includes('2025-06-15', $on));
        $this->assertTrue((new TreeAge(2, 3))->includes('2025-06-15', $on));
        $this->assertTrue((new TreeAge(2, 3))->includes('2023-06-16', $on));
        $this->assertFalse((new TreeAge(2, 3))->includes('2023-06-15', $on));
        $this->assertTrue((new TreeAge(4))->includes('1990-01-01', $on));
        $this->assertFalse((new TreeAge(4))->includes(null, $on));
        $this->assertTrue((new TreeAge)->includes(null, $on));
    }

    #[Test]
    public function amounts_follow_the_trees_age_and_are_worked_out_again_when_asked(): void
    {
        $this->trees($this->north, 'mango', 4, '2025-12-01');
        $this->trees($this->north, 'mango', 6, '2018-01-01');
        $this->trees($this->south, 'mango', 2, '2025-12-01');
        $this->trees($this->south, 'mango', 1, null);
        $plan = $this->start('mango', [
            ['quantity' => 100, 'age_from' => 1, 'age_to' => 1],
            ['quantity' => 1000, 'age_from' => 4],
            ['quantity' => 50, 'age_from' => 2, 'age_to' => 3],
            ['quantity' => 10],
        ]);
        [$young, $old, $middle, $any] = $plan->lines()->get()->all();
        $this->assertSame(['North' => '400 g', 'South' => '200 g'], $this->amounts($young));
        $this->assertSame(['North' => '6 kg'], $this->amounts($old));
        $this->assertSame([], $this->amounts($middle));
        $this->assertSame(['North' => '100 g', 'South' => '30 g'], $this->amounts($any));

        // A year later the young trees are in year 2. A changed amount is a person's own.
        $any->amounts()->where('land_unit_id', $this->north->id)->first()->update(['quantity' => 75]);
        $kept = $old->amounts()->value('id');
        $this->on('2027-01-10');
        $this->actingAs($this->owner);
        Filament::setCurrentPanel(Filament::getPanel('org'));
        Filament::setTenant($this->organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);
        Livewire::test(EditFertilizationPlan::class, ['record' => $plan->id])->callAction('recalculate')->assertHasNoErrors()->assertNotified();

        $this->assertSame([], $this->amounts($young));
        $this->assertSame(['North' => '200 g', 'South' => '100 g'], $this->amounts($middle));
        $this->assertSame(['North' => '75 g', 'South' => '30 g'], $this->amounts($any));
        $this->assertSame($kept, $old->amounts()->value('id'));

        // Nothing left to update.
        $link = BlueprintLink::query()->where('subject_id', $plan->id)->firstOrFail();
        $this->assertSame(['updated' => 0, 'left' => 1], app(FertilizationLines::class)->recalculate($plan->fresh(), $link));
    }

    #[Test]
    public function a_dose_per_hectare_for_an_age_covers_those_trees_share_of_the_area(): void
    {
        $this->north->forceFill(['area_m2' => 10000])->saveQuietly();
        $this->trees($this->north, 'mango', 1, '2025-12-01');
        $this->trees($this->north, 'mango', 3, '2018-01-01');
        $plan = $this->start('mango', [['quantity' => 80, 'unit' => 'kg', 'basis' => 'per_hectare', 'age_from' => 4]]);
        $this->assertSame(['North' => '60 kg'], $this->amounts($plan->lines()->first()));
    }

    #[Test]
    public function fertilizer_given_again_every_few_days_gets_a_new_task_after_each_time(): void
    {
        $this->trees($this->north, 'mango', 1, '2018-01-01');
        $line = $this->plan('mango', ['every_days' => 7]);
        $board = app(TaskBoard::class);

        $this->assertSame(1, $board->createDueFertilizationTasks());
        $this->on('2026-06-25');
        $this->assertSame(0, $board->createDueFertilizationTasks(), 'the first task is still open');
        $board->complete(Task::query()->firstOrFail(), $this->owner);

        $this->on('2026-07-01');
        $this->assertSame(0, $board->createDueFertilizationTasks());
        $this->on('2026-07-02');
        $this->assertSame(1, $board->createDueFertilizationTasks());
        $this->assertSame('2026-07-02', Task::query()->where('status', TaskStatus::Open)->firstOrFail()->due_on->toDateString());
        $this->assertStringContainsString('every 7 days', Task::query()->where('status', TaskStatus::Open)->first()->getRawOriginal('description'));

        // Counted from what was recorded, and a cancelled time is skipped.
        Task::query()->where('status', TaskStatus::Open)->first()->update(['status' => TaskStatus::Cancelled]);
        $warehouse = Warehouse::query()->create(['name' => 'Store', 'farm_id' => $this->farm->id]);
        FertilizerApplication::query()->create(['farm_id' => $this->farm->id, 'fertilization_plan_id' => $line->fertilization_plan_id, 'fertilization_plan_line_id' => $line->id,
            'item_id' => $line->item_id, 'warehouse_id' => $warehouse->id, 'method' => 'soil', 'applied_on' => '2026-07-05']);
        $this->on('2026-07-11');
        $this->assertSame(0, $board->createDueFertilizationTasks());
        $this->on('2026-07-12');
        $this->assertSame(1, $board->createDueFertilizationTasks());
    }

    #[Test]
    public function a_line_for_trees_of_an_age_the_farm_does_not_have_creates_no_task(): void
    {
        $this->trees($this->north, 'mango', 1, '2025-12-01');
        $this->plan('mango', ['every_days' => 7, 'age_from' => 4]);
        $this->assertSame(0, app(TaskBoard::class)->createDueFertilizationTasks());
    }

    #[Test]
    public function water_by_area_is_shown_and_totalled_and_trees_of_each_age_are_watered_on_their_own(): void
    {
        $this->north->forceFill(['area_m2' => 2000])->saveQuietly();
        $this->trees($this->north, 'mango', 1, '2025-12-01');
        $this->trees($this->north, 'mango', 1, '2018-01-01');
        $plan = $this->start('mango', [['every_days' => 3, 'litres_per_m2' => 4.5]], BlueprintKind::Irrigation);
        $plan->update(['land_unit_id' => $this->north->id]);
        $board = app(TaskBoard::class);
        $this->assertSame(1, $board->createDueIrrigationTasks());
        $task = Task::query()->firstOrFail();
        $this->assertStringContainsString('4.5 L per m²', $task->getRawOriginal('description'));
        $this->assertStringContainsString('9 m³ in all', $task->getRawOriginal('description'));
        $task->forceDelete();

        $plan->lines()->delete();
        $young = $plan->lines()->create(['method' => 'drip', 'every_days' => 2, 'litres_per_tree' => 10, 'age_to' => 3, 'sort' => 0]);
        $old = $plan->lines()->create(['method' => 'drip', 'every_days' => 5, 'litres_per_tree' => 80, 'age_from' => 4, 'sort' => 1]);
        Watering::query()->create(['farm_id' => $this->farm->id, 'land_unit_id' => $this->north->id, 'irrigation_plan_id' => $plan->id, 'irrigation_plan_line_id' => $young->id, 'method' => 'drip', 'watered_on' => '2026-06-15']);
        $this->assertSame(1, $board->createDueIrrigationTasks());
        $this->assertStringStartsWith("irrigation:{$old->id}:", Task::query()->firstOrFail()->source_key);
        $this->on('2026-06-17');
        $this->assertSame(1, $board->createDueIrrigationTasks());
    }

    #[Test]
    public function each_sown_section_follows_its_own_planting_date(): void
    {
        $this->actingAs($this->owner);
        $save = fn (LandUnit $unit, array $data) => $this->patchJson("/farms/{$this->farm->id}/land-units/{$unit->id}", $data);
        $save($this->north, ['crop_id' => $this->crop('tomato'), 'planted_on' => '2026-06-20'])->assertJsonValidationErrors('planted_on');
        $save($this->north, ['crop_id' => $this->crop('tomato'), 'planted_on' => '2026-06-01'])->assertOk()
            ->assertJsonPath('land_unit.crop_id', $this->crop('tomato'))->assertJsonPath('land_unit.planted_on', '2026-06-01');
        $save($this->south, ['crop_id' => $this->crop('tomato'), 'planted_on' => '2026-04-20'])->assertOk();

        tenancy()->initialize($this->organization);

        // Day 14 in the north, day 56 in the south.
        $this->plan('tomato', ['growth_stage_id' => $this->stage('tomato', '1')]);
        $board = app(TaskBoard::class);
        $this->assertSame(1, $board->createDueFertilizationTasks());
        $this->assertSame(0, $board->createDueFertilizationTasks());
        $task = Task::query()->firstOrFail();
        $this->assertSame($this->north->id, $task->land_unit_id);
        $this->assertStringContainsString('North', $task->title);

        // Sown again: the same line is due again.
        $save($this->south, ['crop_id' => $this->crop('tomato'), 'planted_on' => '2026-06-05'])->assertOk();
        tenancy()->initialize($this->organization);
        $this->assertSame(1, $board->createDueFertilizationTasks());

        $observation = app(StageRecorder::class)->record($this->farm, ['land_unit_id' => $this->north->id, 'growth_stage_id' => $this->stage('tomato', '1'), 'observed_on' => '2026-06-15']);
        $this->assertSame(0, $observation->deviation_days);
        $this->assertSame($this->crop('tomato'), $observation->crop_id);

        // Removing the crop also removes its date.
        $save($this->north, ['crop_id' => null])->assertOk()->assertJsonPath('land_unit.planted_on', null);
    }

    #[Test]
    public function a_vegetable_blueprint_gives_amounts_for_sown_sections(): void
    {
        $this->north->forceFill(['area_m2' => 5000, 'crop_id' => $this->crop('tomato'), 'planted_on' => '2026-06-01'])->saveQuietly();
        $plan = $this->start('tomato', [['quantity' => 200, 'unit' => 'kg', 'basis' => 'per_hectare']]);
        $this->assertSame(['North' => '100 kg'], $this->amounts($plan->lines()->first()));
    }

    #[Test]
    public function qat_starts_again_after_each_cut_and_a_cancelled_cut_does_not_count(): void
    {
        $this->countFromCuts();
        Season::query()->create(['farm_id' => $this->farm->id, 'name' => '2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $this->trees($this->north, 'qat', 2, '2015-01-01');
        $this->trees($this->south, 'qat', 2, '2015-01-01');
        $this->plan('qat', ['growth_stage_id' => $this->stage('qat', '1')]);
        $board = app(TaskBoard::class);
        $this->assertSame(0, $board->createDueFertilizationTasks(), 'day 165 of the season');

        $cut = $this->cut($this->north, '2026-06-10');
        $this->assertSame(1, $board->createDueFertilizationTasks());
        $this->assertSame($this->north->id, Task::query()->firstOrFail()->land_unit_id);
        $this->assertSame(0, $board->createDueFertilizationTasks());

        $plant = Plant::query()->where('land_unit_id', $this->north->id)->firstOrFail();
        $growth = fn () => app(MapPresenter::class)->growth($plant)['expected'];
        $this->assertCount(1, $growth());
        $cut->update(['cancelled_at' => now()]);
        $this->assertSame([], $growth());

        // The next cut starts the next round.
        $this->on('2026-09-20');
        $this->cut($this->north, '2026-09-15');
        $this->assertSame(1, $board->createDueFertilizationTasks());
    }

    #[Test]
    public function a_stage_can_repeat_in_a_watering_blueprint_only_for_other_ages(): void
    {
        tenancy()->end();
        $this->actingAs(User::factory()->platformAdmin()->create());
        Filament::setTenant(null, isQuiet: true);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $line = fn (?int $from, ?int $to) => ['growth_stage_id' => null, 'method' => 'drip', 'every_days' => 3, 'litres_per_tree' => 20, 'age_from' => $from, 'age_to' => $to];
        $form = fn (array $lines) => Livewire::test(CreateIrrigationBlueprint::class)->fillForm([
            'crop_id' => $this->crop('mango'), 'name' => ['ar' => 'ري', 'en' => 'Water'], 'name_translations' => ['ar' => 'ري', 'en' => 'Water'], 'lines' => $lines,
        ])->call('create');

        $form([$line(1, 3), $line(1, 3)])->assertHasFormErrors();
        $form([$line(3, 1)])->assertHasFormErrors();
        $form([$line(1, 3), $line(4, null)])->assertHasNoFormErrors();
        $this->assertSame(2, PlanBlueprint::query()->firstOrFail()->lines()->count());
    }
}

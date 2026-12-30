<?php

namespace Tests\Feature\Irrigation;

use App\Domains\Access\Enums\Role;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\CropVariety;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Services\FieldHistory;
use App\Domains\Irrigation\Models\IrrigationAsset;
use App\Domains\Irrigation\Models\IrrigationPlan;
use App\Domains\Irrigation\Models\Watering;
use App\Domains\Irrigation\Services\IrrigationSchedule;
use App\Domains\Tasks\Enums\TaskKind;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Services\TaskBoard;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Org\Resources\IrrigationPlanResource\Pages\CreateIrrigationPlan;
use App\Filament\Org\Resources\IrrigationPlanResource\Pages\ListIrrigationPlans;
use App\Http\Controllers\Farms\WateringController;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class IrrigationPlansTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $owner;

    private User $worker;

    private User $viewer;

    private LandUnit $field;

    private LandUnit $blockA;

    private LandUnit $blockB;

    private IrrigationAsset $well;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create(['default_locale' => 'en']);
        $this->farm = $this->farmFor($this->organization);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner, ['name' => 'Owner']);
        $this->worker = $this->memberOf($this->organization, Role::Supervisor, ['name' => 'Worker']);
        $this->viewer = $this->memberOf($this->organization, Role::Viewer, ['name' => 'Viewer']);
        foreach ([$this->worker, $this->viewer] as $user) {
            $this->farm->users()->attach($user->id, ['id' => (string) Str::uuid7()]);
        }
        tenancy()->initialize($this->organization);
        $this->field = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'field', 'name' => 'Field 1']);
        $this->blockA = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'Block A', 'parent_id' => $this->field->id]);
        $this->blockB = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'Block B', 'parent_id' => $this->field->id]);
        $this->well = IrrigationAsset::query()->create(['farm_id' => $this->farm->id, 'type' => 'well', 'name' => 'North well']);
        tenancy()->end();
    }

    private function mango(): string
    {
        return Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', 'mango')->value('id');
    }

    private function variety(): string
    {
        return CropVariety::query()->withoutGlobalScopes()->where('crop_id', $this->mango())->value('id');
    }

    private function plan(string $name, array $attributes = [], array $line = []): IrrigationPlan
    {
        tenancy()->initialize($this->organization);
        $plan = IrrigationPlan::query()->create(['farm_id' => $this->farm->id, 'crop_id' => $this->mango(), 'name' => $name, ...$attributes]);
        $plan->lines()->create(['method' => 'drip', 'every_days' => 3, 'litres_per_tree' => 40, 'irrigation_asset_id' => $this->well->id, 'sort' => 0, ...$line]);
        tenancy()->end();

        return $plan->refresh();
    }

    private function plant(LandUnit $unit, float $longitude = 44.2, array $data = []): string
    {
        return $this->actingAs($this->owner)->postJson("/farms/{$this->farm->id}/plants", [
            'longitude' => $longitude, 'latitude' => 15.35, 'crop_id' => $this->mango(), 'land_unit_id' => $unit->id, ...$data,
        ])->assertCreated()->json('plant.id');
    }

    private function water(LandUnit $unit, string $on, array $data = []): void
    {
        $this->actingAs($this->worker)->postJson("/farms/{$this->farm->id}/waterings", [
            'land_unit_id' => $unit->id, 'method' => 'drip', 'watered_on' => $on, 'hours' => 2, ...$data,
        ])->assertCreated();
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
    public function the_most_specific_plan_applies(): void
    {
        $crop = $this->plan('Mango, whole farm');
        $variety = $this->plan('Mango variety', ['crop_variety_id' => $this->variety()]);
        $field = $this->plan('Mango in field 1', ['land_unit_id' => $this->field->id]);
        $schedule = app(IrrigationSchedule::class);
        $pathA = $schedule->path([$this->blockA->id]);

        $this->assertSame([$this->blockA->id, $this->field->id], $pathA, 'the area, then the areas above it');
        $this->assertSame($field->id, $schedule->planFor($this->farm, $this->mango(), null, $pathA)?->id, 'an area plan wins over a crop plan');
        $this->assertSame($field->id, $schedule->planFor($this->farm, $this->mango(), $this->variety(), $pathA)?->id, 'an area plan wins over a variety plan');
        $this->assertSame($variety->id, $schedule->planFor($this->farm, $this->mango(), $this->variety(), [])?->id, 'a variety plan wins over a crop plan');
        $this->assertSame($crop->id, $schedule->planFor($this->farm, $this->mango(), null, [])?->id);

        $blockVariety = $this->plan('Block A variety', ['land_unit_id' => $this->blockA->id, 'crop_variety_id' => $this->variety()]);
        $blockCrop = $this->plan('Block A', ['land_unit_id' => $this->blockA->id]);
        $this->assertSame($blockVariety->id, $schedule->planFor($this->farm, $this->mango(), $this->variety(), $pathA)?->id, 'area and variety first');
        $this->assertSame($blockCrop->id, $schedule->planFor($this->farm, $this->mango(), null, $pathA)?->id, 'a smaller area wins over a bigger one');

        $blockCrop->update(['is_active' => false]);
        $this->assertSame($field->id, $schedule->planFor($this->farm, $this->mango(), null, $pathA)?->id, 'inactive plans are ignored');
    }

    #[Test]
    public function the_owner_writes_a_plan_and_turns_watering_tasks_off_for_a_farm(): void
    {
        $this->enterPanel($this->owner);
        Livewire::test(CreateIrrigationPlan::class)
            ->fillForm([
                'name' => 'Mango drip', 'farm_id' => $this->farm->id, 'crop_id' => $this->mango(), 'crop_variety_id' => $this->variety(),
                'land_unit_id' => $this->blockA->id,
                'lines' => [
                    ['method' => 'drip', 'every_days' => 3, 'litres_per_tree' => 40, 'hours' => 2, 'irrigation_asset_id' => $this->well->id],
                    ['method' => 'rain_fed'],
                ],
            ])
            ->call('create')->assertHasNoFormErrors();
        $plan = IrrigationPlan::query()->with('lines')->firstOrFail();
        $this->assertSame($this->blockA->id, $plan->land_unit_id);
        $this->assertSame([3, null], $plan->lines->pluck('every_days')->all());

        Livewire::test(CreateIrrigationPlan::class)
            ->fillForm(['name' => 'No frequency', 'farm_id' => $this->farm->id, 'crop_id' => $this->mango(), 'lines' => [['method' => 'drip']]])
            ->call('create')->assertHasFormErrors(['lines.0.every_days' => 'required']);

        Livewire::test(ListIrrigationPlans::class)
            ->assertCanSeeTableRecords([$plan])
            ->callAction('watering_tasks', ['farm_id' => $this->farm->id, 'irrigation_tasks' => false])
            ->assertHasNoActionErrors();
        $this->assertFalse($this->farm->refresh()->irrigation_tasks);
    }

    #[Test]
    public function workers_record_waterings_and_viewers_cannot(): void
    {
        $this->plan('Mango drip');
        $tree = $this->plant($this->blockA);
        $line = IrrigationPlan::query()->withoutGlobalScopes()->firstOrFail()->lines()->firstOrFail();

        $this->actingAs($this->worker)->postJson("/farms/{$this->farm->id}/waterings", [
            'irrigation_plan_line_id' => $line->id, 'land_unit_id' => $this->blockA->id, 'watered_on' => today()->toDateString(), 'hours' => 1.5,
        ])->assertCreated();
        $watering = Watering::query()->withoutGlobalScopes()->firstOrFail();
        $this->assertSame('drip', $watering->method->value, 'the method comes from the plan line');
        $this->assertSame($this->well->id, $watering->irrigation_asset_id, 'and the water source too');
        $this->assertSame($this->worker->id, $watering->created_by);

        $this->actingAs($this->worker)->postJson("/farms/{$this->farm->id}/waterings", [
            'plant_ids' => [$tree], 'method' => 'manual', 'watered_on' => today()->toDateString(), 'litres' => 30,
        ])->assertCreated();
        $this->assertSame(1, Watering::query()->withoutGlobalScopes()->where('plant_count', 1)->count());

        $other = $this->farmFor($this->organization);
        tenancy()->initialize($this->organization);
        $foreign = LandUnit::query()->create(['farm_id' => $other->id, 'type' => 'block', 'name' => 'Elsewhere']);
        tenancy()->end();
        $this->actingAs($this->worker)->postJson("/farms/{$this->farm->id}/waterings", [
            'land_unit_id' => $foreign->id, 'method' => 'drip', 'watered_on' => today()->toDateString(),
        ])->assertUnprocessable()->assertJsonValidationErrors('land_unit_id');
        $this->actingAs($this->worker)->postJson("/farms/{$this->farm->id}/waterings", [
            'land_unit_id' => $this->blockA->id, 'watered_on' => today()->toDateString(),
        ])->assertUnprocessable()->assertJsonValidationErrors('method');
        $this->actingAs($this->worker)->postJson("/farms/{$this->farm->id}/waterings", [
            'land_unit_id' => $this->blockA->id, 'method' => 'drip', 'watered_on' => now($this->farm->timezone)->addDay()->toDateString(),
        ])->assertUnprocessable()->assertJsonValidationErrors('watered_on');
        $this->actingAs($this->viewer)->postJson("/farms/{$this->farm->id}/waterings", [
            'land_unit_id' => $this->blockA->id, 'method' => 'drip', 'watered_on' => today()->toDateString(),
        ])->assertForbidden();

        $timeline = collect($this->actingAs($this->owner)->getJson("/farms/{$this->farm->id}/plants/{$tree}/timeline")->json('timeline'));
        $this->assertSame(2, $timeline->where('type', 'watering')->count(), 'the tree card lists its block\'s watering and its own');
    }

    #[Test]
    public function the_map_offers_the_watering_dialog(): void
    {
        $this->plan('Mango drip');
        $this->actingAs($this->worker)->get("/farms/{$this->farm->id}/map")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('can.irrigation', true)
                ->has('options.irrigation.plans', 1)
                ->where('options.irrigation.plans.0.lines.0.due_now', true)
                ->where('options.irrigation.sources.0.label', 'North well')
                ->has('urls.waterings'));
    }

    #[Test]
    public function a_watering_task_is_created_when_a_watering_is_due(): void
    {
        $this->plan('Block A drip', ['land_unit_id' => $this->blockA->id]);
        $board = app(TaskBoard::class);
        $today = CarbonImmutable::now($this->farm->timezone)->startOfDay();

        $this->assertSame(1, $board->createDueIrrigationTasks($today), 'never watered: due today');
        $this->assertSame(0, $board->createDueIrrigationTasks($today), 'once per due day');
        $task = Task::query()->withoutGlobalScopes()->firstOrFail();
        $this->assertSame(TaskKind::Irrigation, $task->kind);
        $this->assertSame($this->blockA->id, $task->land_unit_id);
        $this->assertSame('Water Block A', $task->getRawOriginal('title'), "kept in the organization's language");

        $this->water($this->field, $today->toDateString());
        $this->assertSame(0, $board->createDueIrrigationTasks($today->addDays(2)), 'watering the field above it counts');
        $this->assertSame(1, $board->createDueIrrigationTasks($today->addDays(3)), 'due again 3 days later');

        $this->farm->update(['irrigation_tasks' => false]);
        $this->assertSame(0, $board->createDueIrrigationTasks($today->addDays(4)), 'the farm turned watering tasks off');
        $this->farm->update(['irrigation_tasks' => true]);
        IrrigationPlan::query()->withoutGlobalScopes()->update(['auto_tasks' => false]);
        $this->assertSame(0, $board->createDueIrrigationTasks($today->addDays(4)), 'the plan turned them off');
    }

    #[Test]
    public function the_case_history_shows_the_plan_the_waterings_and_what_was_missed(): void
    {
        $this->plan('Block A drip', ['land_unit_id' => $this->blockA->id]);
        $tree = $this->plant($this->blockA);
        $today = CarbonImmutable::now($this->farm->timezone)->startOfDay();
        $this->water($this->blockA, $today->subDays(20)->toDateString());
        $this->water($this->blockA, $today->subDays(18)->toDateString());
        $this->water($this->blockB, $today->subDays(10)->toDateString());
        $this->water($this->blockA, $today->subDays(8)->toDateString());
        $this->actingAs($this->owner)->post("/farms/{$this->farm->id}/cases", [
            'target' => 'plants', 'plant_ids' => [$tree], 'severity' => 'moderate', 'description' => 'Wilting',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $case = HealthCase::query()->withoutGlobalScopes()->firstOrFail();

        $irrigation = collect(app(FieldHistory::class)->forCase($case)['irrigation']['entries']);

        $plan = $irrigation->firstWhere('kind', 'plan');
        $this->assertSame(__('history.plan_in_effect', ['name' => 'Block A drip']), $plan['title']);
        $this->assertTrue($plan['warning'], 'last watered 8 days ago on a 3-day plan');
        $this->assertContains(__('history.late', ['days' => 5]), $plan['details']);
        $waterings = $irrigation->whereNull('kind')->values();
        $this->assertCount(3, $waterings, 'block B\'s watering is not this tree\'s');
        $this->assertSame([true, false, false], $waterings->pluck('warning')->all(), 'the 10-day gap is flagged');
        $this->assertNull($irrigation->firstWhere('kind', 'equipment'), 'the well is linked to no area');
    }

    #[Test]
    public function a_plan_without_an_area_suggests_the_area_that_holds_its_crop(): void
    {
        $this->plan('Mango');
        $area = fn () => WateringController::options($this->farm)['plans'][0]['area_id'];

        $this->assertNull($area(), 'nothing planted yet');
        $this->plant($this->blockA);
        $this->assertSame($this->blockA->id, $area());
        $this->plant($this->blockB, 44.21);
        $this->assertSame($this->field->id, $area(), 'both blocks are in the field');
        tenancy()->initialize($this->organization);
        LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'field', 'name' => 'Field 2', 'crop_id' => $this->mango()]);
        tenancy()->end();
        $this->assertNull($area(), 'the crop grows in separate fields, so the person chooses');
    }
}

<?php

namespace Tests\Feature\Tasks;

use App\Domains\Access\Enums\Role;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Harvest\Enums\HarvestPlanStatus;
use App\Domains\Harvest\Models\HarvestPlan;
use App\Domains\Health\Enums\PrescriptionStatus;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\Prescription;
use App\Domains\Health\Services\HealthCases;
use App\Domains\Health\Services\Prescriptions;
use App\Domains\Tasks\Enums\TaskKind;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Deleting an area on the map, and what happens to the work planned for it. */
class AreaTasksTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $owner;

    private LandUnit $field;

    private LandUnit $block;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create();
        $this->farm = $this->farmFor($this->organization);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner);
        tenancy()->initialize($this->organization);
        $this->field = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'field', 'name' => 'North']);
        $this->block = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'Block A', 'parent_id' => $this->field->id]);
    }

    private function mango(): string
    {
        return Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', 'mango')->firstOrFail()->id;
    }

    private function task(LandUnit $unit, TaskStatus $status = TaskStatus::Open): Task
    {
        return Task::query()->create(['farm_id' => $this->farm->id, 'land_unit_id' => $unit->id, 'title' => 'Prune', 'kind' => TaskKind::General, 'status' => $status]);
    }

    /** Signs a prescription with one application for the case. */
    private function prescribe(HealthCase $case): Prescription
    {
        $service = app(Prescriptions::class);
        $draft = $service->draft($case, $this->owner);
        $draft->update(['applications' => 1]);
        $draft->lines()->create(['name' => 'Neem oil', 'dose' => 3, 'dose_unit' => 'g_per_l', 'method' => 'spray']);

        return $service->sign($draft, $this->owner);
    }

    #[Test]
    public function its_open_tasks_are_counted_first_and_then_cancelled(): void
    {
        $open = [$this->task($this->block), $this->task($this->block)];
        $done = $this->task($this->block, TaskStatus::Done);
        $elsewhere = $this->task($this->field);
        $plan = HarvestPlan::query()->create(['farm_id' => $this->farm->id, 'land_unit_id' => $this->block->id, 'crop_id' => $this->mango(), 'planned_on' => now()->toDateString(),
            'status' => HarvestPlanStatus::Planned, 'task_id' => $open[1]->id]);
        $url = "/farms/{$this->farm->id}/land-units/{$this->block->id}";

        $this->actingAs($this->owner)->getJson("{$url}/deletion")->assertOk()->assertExactJson(['open_tasks' => 2]);
        $this->assertSame(TaskStatus::Open, $open[0]->refresh()->status, 'asking changes nothing');

        $left = $this->deleteJson($url)->assertOk()->json('tasks');
        $this->assertNotContains($open[0]->id, collect($left)->where('status', 'open')->pluck('id'));
        foreach ($open as $task) {
            $this->assertSame(TaskStatus::Cancelled, $task->refresh()->status);
        }
        $this->assertSame(TaskStatus::Done, $done->refresh()->status);
        $this->assertSame(TaskStatus::Open, $elsewhere->refresh()->status);
        $this->assertSame(HarvestPlanStatus::Cancelled, $plan->refresh()->status);
    }

    #[Test]
    public function only_people_who_may_delete_the_area_are_told(): void
    {
        $worker = $this->memberOf($this->organization, Role::Worker);
        $this->actingAs($worker)->getJson("/farms/{$this->farm->id}/land-units/{$this->block->id}/deletion")->assertForbidden();
    }

    #[Test]
    public function treating_the_area_stops_but_treating_its_plants_goes_on(): void
    {
        $plant = $this->actingAs($this->owner)->postJson("/farms/{$this->farm->id}/plants", ['longitude' => 44.2, 'latitude' => 15.35, 'crop_id' => $this->mango(), 'land_unit_id' => $this->block->id])
            ->assertCreated()->json('plant.id');
        tenancy()->initialize($this->organization);
        $report = fn (array $target) => app(HealthCases::class)->open($this->farm, $this->owner, [...$target, 'severity' => 'moderate', 'description' => 'Spots']);
        $onArea = $this->prescribe($report(['target' => 'area', 'land_unit_id' => $this->block->id]));
        $onPlant = $this->prescribe($report(['target' => 'plants', 'plant_ids' => [$plant]]));

        $this->actingAs($this->owner)->deleteJson("/farms/{$this->farm->id}/land-units/{$this->block->id}")->assertOk();

        $this->assertSame(PrescriptionStatus::Cancelled, $onArea->refresh()->status);
        $this->assertSame(0, Task::query()->withoutGlobalScopes()->where('health_case_id', $onArea->health_case_id)->where('status', TaskStatus::Open)->count());
        $this->assertSame(PrescriptionStatus::Signed, $onPlant->refresh()->status);
        $this->assertSame([$this->field->id, $this->field->id], Task::query()->withoutGlobalScopes()->where('health_case_id', $onPlant->health_case_id)
            ->where('status', TaskStatus::Open)->pluck('land_unit_id')->all());
    }

    #[Test]
    public function a_report_on_an_area_without_plants_knows_its_crop(): void
    {
        $crop = fn (LandUnit $unit) => app(HealthCases::class)->open($this->farm, $this->owner, [
            'target' => 'area', 'land_unit_id' => $unit->id, 'severity' => 'low', 'description' => 'Spots',
        ])->crop_id;
        $this->assertNull($crop($this->block));

        $this->block->update(['crop_id' => $this->mango()]);
        $this->assertSame($this->mango(), $crop($this->block));
        $this->assertSame($this->mango(), $crop($this->field), 'the crop of the area inside it');

        $this->block->update(['crop_id' => null]);
        $this->field->update(['crop_id' => $this->mango()]);
        $this->assertSame($this->mango(), $crop($this->block->refresh()), 'the crop of the field around it');
    }

    #[Test]
    public function changing_many_records_at_once_moves_their_sync_version(): void
    {
        [$a, $b] = [$this->task($this->block), $this->task($this->block)];
        $seen = (int) DB::selectOne("SELECT nextval('sync_version_seq') AS v")->v;

        Task::query()->whereKey([$a->id, $b->id])->update(['title' => 'Prune hard']);
        $versions = Task::query()->whereKey([$a->id, $b->id])->pluck('sync_version');
        $this->assertGreaterThan($seen, $versions->min());
        $this->assertCount(2, $versions->unique());
    }
}

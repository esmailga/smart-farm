<?php

namespace Tests\Feature\Tasks;

use App\Domains\Access\Enums\Role;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\GrowthStage;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Inventory\Enums\ItemType;
use App\Domains\Inventory\Enums\MovementType;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\InventoryLedger;
use App\Domains\Tasks\Enums\TaskSource;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Notifications\TaskAssigned;
use App\Domains\Tasks\Services\TaskBoard;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Org\Resources\FertilizationPlanResource\Pages\ListFertilizationPlans;
use App\Filament\Org\Resources\TaskResource\Pages\CreateTask;
use App\Filament\Org\Resources\TaskResource\Pages\ListTasks;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class TasksTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $supervisor;

    private User $ali;

    private User $saleh;

    private LandUnit $block;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create(['default_locale' => 'ar', 'currency' => 'YER']);
        $this->farm = $this->farmFor($this->organization);
        $this->supervisor = $this->memberOf($this->organization, Role::Supervisor);
        $this->ali = $this->memberOf($this->organization, Role::Worker, ['name' => 'علي']);
        $this->saleh = $this->memberOf($this->organization, Role::Worker, ['name' => 'صالح']);
        foreach ([$this->supervisor, $this->ali, $this->saleh] as $user) {
            $this->farm->users()->attach($user->id, ['id' => (string) Str::uuid7()]);
        }
        tenancy()->initialize($this->organization);
        $this->block = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'قطعة أ']);
        tenancy()->end();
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
    public function supervisors_assign_tasks_and_each_worker_finishes_their_own_part(): void
    {
        Notification::fake();
        $this->enterPanel($this->supervisor);
        Livewire::test(CreateTask::class)
            ->fillForm([
                'title' => 'تقليم الأشجار', 'farm_id' => $this->farm->id, 'land_unit_id' => $this->block->id, 'kind' => 'general',
                'due_on' => now()->addDays(2)->toDateString(), 'assignee_ids' => [$this->ali->id, $this->saleh->id],
            ])
            ->call('create')->assertHasNoFormErrors();
        $task = Task::query()->with('assignees')->firstOrFail();
        $this->assertCount(2, $task->assignees);
        Notification::assertSentTo([$this->ali, $this->saleh], TaskAssigned::class);
        tenancy()->end();

        $complete = "/farms/{$this->farm->id}/tasks/{$task->id}/complete";
        $this->actingAs($this->ali)->postJson($complete)->assertOk();
        $this->assertSame(TaskStatus::Open, $task->refresh()->status);
        $this->actingAs($this->saleh)->postJson($complete)->assertOk();
        $task->refresh();
        $this->assertSame(TaskStatus::Done, $task->status);
        $this->assertNotNull($task->completed_at);
        // Finished tasks can't be finished again; the supervisor can't finish workers' parts.
        $this->actingAs($this->ali)->postJson($complete)->assertForbidden();

        // Workers only see their own tasks on the map.
        $this->actingAs($this->ali)->get("/farms/{$this->farm->id}/map")
            ->assertInertia(fn (AssertableInertia $page) => $page->has('tasks', 1)->where('tasks.0.my_part', 'done')->where('can.tasks_manage', false));
    }

    #[Test]
    public function the_farm_switch_lets_every_worker_create_tasks_and_otherwise_only_chosen_workers_can(): void
    {
        $url = "/farms/{$this->farm->id}/tasks";
        $this->actingAs($this->ali)->postJson($url, ['title' => 'ري القطعة'])->assertForbidden();

        $this->enterPanel($this->supervisor);
        Livewire::test(ListTasks::class)
            ->callAction('task_settings', ['farm_id' => $this->farm->id, 'workers_create_tasks' => false, 'allowed_workers' => [$this->ali->id]])
            ->assertHasNoActionErrors();
        tenancy()->end();

        $this->actingAs($this->ali)->postJson($url, ['title' => 'ري القطعة', 'assignees' => [$this->saleh->id]])->assertCreated();
        $this->actingAs($this->saleh)->postJson($url, ['title' => 'ري'])->assertForbidden();
        // A worker's task is theirs alone, whatever they send.
        $task = Task::query()->withoutGlobalScopes()->with('assignees')->firstOrFail();
        $this->assertSame(TaskSource::Worker, $task->source);
        $this->assertSame([$this->ali->id], $task->assignees->pluck('user_id')->all());

        // With the farm switch on, every worker can, and the per-worker setting doesn't apply.
        $this->farm->update(['workers_create_tasks' => true]);
        $this->actingAs($this->saleh)->postJson($url, ['title' => 'ري'])->assertCreated();
        // Workers can delete their own open tasks, not others'.
        $this->actingAs($this->saleh)->deleteJson("{$url}/{$task->id}")->assertForbidden();
        $this->actingAs($this->ali)->deleteJson("{$url}/{$task->id}")->assertOk();
    }

    #[Test]
    public function fertilization_tasks_come_from_the_plan_and_finish_with_the_recorded_application(): void
    {
        tenancy()->initialize($this->organization);
        $urea = InventoryItem::query()->create(['type' => ItemType::Fertilizer, 'name' => 'يوريا', 'dimension' => 'mass', 'default_unit' => 'kg']);
        $store = Warehouse::query()->create(['name' => 'مخزن', 'farm_id' => $this->farm->id]);
        app(InventoryLedger::class)->record($store, $urea, MovementType::Purchase, ['quantity' => 100, 'unit' => 'kg', 'total_cost' => 1000]);
        $crop = Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', 'mango')->firstOrFail();
        $plan = FertilizationPlan::query()->create(['farm_id' => $this->farm->id, 'crop_id' => $crop->id, 'name' => 'خطة المانجو']);
        $line = $plan->lines()->create(['item_id' => $urea->id, 'method' => 'soil', 'sort' => 0,
            'growth_stage_id' => GrowthStage::query()->where('crop_id', $crop->id)->where('bbch_code', '6')->value('id')]);
        $line->amounts()->create(['land_unit_id' => $this->block->id, 'quantity' => 10, 'unit' => 'kg']);
        tenancy()->end();

        // By button, from the plan.
        $this->enterPanel($this->supervisor);
        Livewire::test(ListFertilizationPlans::class)
            ->callTableAction('create_task', $plan, ['line_id' => $line->id, 'due_on' => now()->toDateString(), 'assignees' => [$this->ali->id]])
            ->assertHasNoTableActionErrors();
        tenancy()->end();
        $task = Task::query()->withoutGlobalScopes()->firstOrFail();
        $this->assertSame($line->id, $task->fertilization_plan_line_id);
        $this->assertStringContainsString('يوريا', $task->title);
        // The automatic run (and a second button press) don't make a second task for the same line and season.
        app(TaskBoard::class)->forPlanLine($line, null);
        $this->assertSame(1, Task::query()->withoutGlobalScopes()->count());

        $application = $this->actingAs($this->ali)->postJson("/farms/{$this->farm->id}/fertilizer-applications", [
            'fertilization_plan_line_id' => $line->id, 'warehouse_id' => $store->id, 'applied_on' => now()->toDateString(),
            'areas' => [['land_unit_id' => $this->block->id, 'quantity' => 9, 'unit' => 'kg']],
        ])->assertCreated()->json('application.id');
        $this->actingAs($this->ali)->postJson("/farms/{$this->farm->id}/tasks/{$task->id}/complete", ['fertilizer_application_id' => $application])->assertOk();
        $this->assertSame(TaskStatus::Done, $task->refresh()->status);
        $this->assertSame($application, $task->assignees()->value('fertilizer_application_id'));
    }

    #[Test]
    public function a_task_the_system_wrote_reads_in_each_language_until_someone_rewrites_it(): void
    {
        tenancy()->initialize($this->organization);
        $task = app(TaskBoard::class)->create($this->farm, $this->organization->id, [
            'text' => fn (): array => ['title' => __('messages.task_watering_title', ['area' => 'A1']), 'description' => __('fields.whole_farm')],
        ], [], null);

        $title = fn (string $locale) => $this->app->setLocale($locale) ?? $task->fresh()->title;
        $this->assertSame('ري A1', $title('ar'));
        $this->assertSame('Water A1', $title('en'));
        $this->assertSame('ري A1', $task->getRawOriginal('title'));

        // Saving the form without changing the words keeps both languages.
        $task->fresh()->update(['title' => 'Water A1', 'due_on' => '2026-09-01']);
        $this->assertSame('ري A1', $title('ar'));

        $this->app->setLocale('en');
        $task->fresh()->update(['title' => 'Water A1 twice']);
        $this->assertSame('Water A1 twice', $title('ar'));
        $this->assertSame('Water A1 twice', $title('en'));
        $this->assertSame(__('fields.whole_farm', locale: 'ar'), $this->app->setLocale('ar') ?? $task->fresh()->description);
    }
}

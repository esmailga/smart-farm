<?php

namespace Tests\Feature\Engineer;

use App\Domains\Access\Enums\Role;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Calendar\Models\CropCalendar;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Equipment\Models\Equipment;
use App\Domains\Equipment\Models\EquipmentType;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Services\HealthCases;
use App\Domains\Inventory\Models\InventoryBalance;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Engineer\Widgets\NewCases;
use App\Filament\Engineer\Widgets\PlansToApprove;
use App\Filament\Engineer\Widgets\TasksDue;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class EngineerPanelTest extends TestCase
{
    private Organization $organization;

    private User $owner;

    private User $engineer;

    private Farm $farmA;

    private Farm $farmB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create(['default_locale' => 'en']);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner);
        $this->farmA = $this->farmFor($this->organization, ['name' => 'Farm A']);
        $this->farmB = $this->farmFor($this->organization, ['name' => 'Farm B']);
        $this->engineer = $this->memberOf($this->organization, Role::AgriEngineer, ['locale' => 'en']);
        $this->farmA->users()->attach($this->engineer->id, ['id' => (string) Str::uuid7()]);
        $this->subscribe($this->farmA, 'basic', ['agri_doctor', 'agri_engineer']);
    }

    private function openPanel(): void
    {
        $this->actingAs($this->engineer);
        Filament::setCurrentPanel(Filament::getPanel('engineer'));
        Filament::setTenant($this->organization);
        tenancy()->initialize($this->organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);
    }

    private function inTenant(callable $callback): mixed
    {
        tenancy()->initialize($this->organization);
        try {
            return $callback();
        } finally {
            tenancy()->end();
        }
    }

    private function plan(Farm $farm, string $name, array $attributes = []): FertilizationPlan
    {
        return $this->inTenant(fn () => FertilizationPlan::query()->create([
            'farm_id' => $farm->id, 'crop_id' => Crop::query()->where('code', 'mango')->value('id'), 'name' => $name, ...$attributes,
        ]));
    }

    private function task(Farm $farm, string $title, ?string $due, array $attributes = []): Task
    {
        return $this->inTenant(fn () => Task::query()->create(['farm_id' => $farm->id, 'title' => $title, 'due_on' => $due, ...$attributes]));
    }

    private function healthCase(Farm $farm): HealthCase
    {
        return $this->inTenant(function () use ($farm): HealthCase {
            $unit = LandUnit::query()->create(['farm_id' => $farm->id, 'type' => 'field', 'name' => 'Field']);

            return app(HealthCases::class)->open($farm, $this->owner, ['target' => 'area', 'land_unit_id' => $unit->id, 'severity' => 'low', 'description' => 'Spots']);
        });
    }

    #[Test]
    public function an_engineer_sees_only_the_farms_they_are_given(): void
    {
        $planA = $this->plan($this->farmA, 'Plan on A');
        $planB = $this->plan($this->farmB, 'Plan on B');
        $caseA = $this->healthCase($this->farmA);
        $caseB = $this->healthCase($this->farmB);
        $base = "/engineer/{$this->organization->slug}";

        $this->actingAs($this->engineer)->get('/engineer')->assertRedirect($base);
        $this->actingAs($this->engineer)->get($base)->assertOk()->assertSee('Plan on A')->assertDontSee('Plan on B');
        $this->actingAs($this->engineer)->get("{$base}/fertilization-plans")->assertOk()->assertSee('Plan on A')->assertDontSee('Plan on B');
        $this->actingAs($this->engineer)->get("{$base}/fertilization-plans/{$planA->id}/edit")->assertOk();
        $this->actingAs($this->engineer)->get("{$base}/fertilization-plans/{$planB->id}/edit")->assertNotFound();
        $this->actingAs($this->engineer)->get("{$base}/health-cases/{$caseA->id}")->assertOk();
        $this->actingAs($this->engineer)->get("{$base}/health-cases/{$caseB->id}")->assertNotFound();
    }

    #[Test]
    public function only_engineers_can_open_the_panel(): void
    {
        foreach ([Role::AgriDoctor, Role::FarmManager, Role::Supervisor, Role::Worker, Role::Viewer] as $role) {
            $member = $this->memberOf($this->organization, $role);
            $this->farmA->users()->attach($member->id, ['id' => (string) Str::uuid7()]);
            $this->actingAs($member)->get('/engineer')->assertForbidden();
        }
        $this->actingAs($this->owner)->get('/engineer')->assertForbidden();
        $this->actingAs($this->engineer)->get('/doctor')->assertForbidden();

        $expired = $this->memberOf($this->organization, Role::AgriEngineer, [], ['membership_type' => 'consultant', 'expires_at' => now()->subDay()]);
        $this->actingAs($expired)->get('/engineer')->assertForbidden();
    }

    #[Test]
    public function only_farms_with_the_add_on_appear_in_the_panel(): void
    {
        // Assigned to Farm B too, but Farm B only has the doctor add-on.
        $this->farmB->users()->attach($this->engineer->id, ['id' => (string) Str::uuid7()]);
        $this->subscribe($this->farmB, 'basic', ['agri_doctor']);
        $this->plan($this->farmB, 'Plan on B');
        $this->task($this->farmB, 'Task on B', today()->toDateString());
        $caseB = $this->healthCase($this->farmB);
        $this->inTenant(function (): void {
            $type = EquipmentType::query()->where('code', 'tractor')->value('id');
            $mango = Crop::query()->where('code', 'mango')->value('id');
            foreach ([[$this->farmA->id, 'A'], [$this->farmB->id, 'B'], [null, 'Shared']] as [$farmId, $name]) {
                Equipment::query()->create(['name' => "Tractor {$name}", 'farm_id' => $farmId, 'equipment_type_id' => $type]);
                $warehouse = Warehouse::query()->create(['name' => "Store {$name}", 'farm_id' => $farmId]);
                $item = InventoryItem::query()->create(['name' => "Urea {$name}", 'type' => 'fertilizer', 'dimension' => 'mass', 'default_unit' => 'kg']);
                InventoryBalance::query()->create(['warehouse_id' => $warehouse->id, 'item_id' => $item->id, 'quantity_base' => 5]);
            }
            CropCalendar::query()->create(['crop_id' => $mango, 'farm_id' => $this->farmB->id, 'mode' => 'days']);
        });
        $base = "/engineer/{$this->organization->slug}";
        $org = "/org/{$this->organization->slug}";

        $this->actingAs($this->engineer)->get($base)->assertOk()->assertDontSee('Plan on B')->assertDontSee('Task on B');
        $this->actingAs($this->engineer)->get("{$base}/fertilization-plans")->assertOk()->assertDontSee('Plan on B');
        $this->actingAs($this->engineer)->get("{$base}/tasks")->assertOk()->assertDontSee('Task on B');
        $this->actingAs($this->engineer)->get("{$base}/health-cases/{$caseB->id}")->assertNotFound();
        $this->actingAs($this->engineer)->get("{$base}/crop-calendars")->assertOk()->assertDontSee('Farm B');
        $this->actingAs($this->engineer)->get("{$base}/equipment")->assertOk()->assertSee('Tractor A')->assertSee('Tractor Shared')->assertDontSee('Tractor B');
        $this->actingAs($this->engineer)->get("{$base}/inventory-balances")->assertOk()->assertSee('Urea A')->assertSee('Urea Shared')->assertDontSee('Urea B');

        // The organization panel is unchanged.
        $this->actingAs($this->engineer)->get("{$org}/fertilization-plans")->assertOk()->assertSee('Plan on B');
        $this->actingAs($this->engineer)->get("{$org}/equipment")->assertOk()->assertSee('Tractor B');
    }

    #[Test]
    public function an_engineer_without_an_add_on_farm_cannot_open_the_panel(): void
    {
        $engineer = $this->memberOf($this->organization, Role::AgriEngineer);
        $this->actingAs($engineer)->get('/engineer')->assertForbidden();
        $this->farmB->users()->attach($engineer->id, ['id' => (string) Str::uuid7()]);
        $this->subscribe($this->farmB, 'basic', ['agri_doctor']);
        $this->actingAs($engineer)->get('/engineer')->assertForbidden();
        $this->actingAs($engineer)->get("/org/{$this->organization->slug}/fertilization-plans")->assertOk();
    }

    #[Test]
    public function the_engineer_switches_only_between_organizations_where_they_are_an_engineer(): void
    {
        $second = Organization::factory()->create();
        $asViewer = Organization::factory()->create();
        foreach ([[$second, Role::AgriEngineer], [$asViewer, Role::Viewer]] as [$organization, $role]) {
            $this->engineer->organizations()->attach($organization->id, ['id' => (string) Str::uuid7(), 'membership_type' => 'consultant', 'status' => 'active']);
            app(AccessManager::class)->assignRole($this->engineer, $organization, $role);
            $this->provide($this->engineer, $organization);
            $farm = $this->farmFor($organization);
            $farm->users()->attach($this->engineer->id, ['id' => (string) Str::uuid7()]);
            $this->subscribe($farm, 'basic', ['agri_engineer']);
        }

        $this->assertEqualsCanonicalizing([$this->organization->id, $second->id], $this->engineer->engineerOrganizations()->pluck('id')->all());
        $this->actingAs($this->engineer)->get("/engineer/{$second->slug}")->assertOk();
        $this->actingAs($this->engineer)->get("/engineer/{$asViewer->slug}")->assertNotFound();
        $this->actingAs($this->engineer)->get("/org/{$asViewer->slug}")->assertOk();
    }

    #[Test]
    public function the_home_page_lists_tasks_due_plans_to_approve_and_new_cases(): void
    {
        $overdue = $this->task($this->farmA, 'Overdue', today()->subDay()->toDateString());
        $soon = $this->task($this->farmA, 'Soon', today()->addDays(7)->toDateString());
        $hidden = [
            $this->task($this->farmA, 'Later', today()->addDays(8)->toDateString()),
            $this->task($this->farmA, 'No date', null),
            $this->task($this->farmA, 'Finished', today()->toDateString(), ['status' => 'done']),
            $this->task($this->farmB, 'Other farm', today()->toDateString()),
        ];
        $new = $this->plan($this->farmA, 'New plan');
        $approved = $this->plan($this->farmA, 'Approved plan');
        $changed = $this->plan($this->farmA, 'Changed plan');
        $inactive = $this->plan($this->farmA, 'Inactive plan', ['is_active' => false]);
        $approved->approve($this->engineer, null);
        $changed->approve($this->engineer, null);
        $changed->update(['name' => 'Changed plan 2']);
        $caseA = $this->healthCase($this->farmA);
        $caseB = $this->healthCase($this->farmB);

        $this->openPanel();
        Livewire::test(TasksDue::class)->assertCanSeeTableRecords([$overdue, $soon], inOrder: true)->assertCanNotSeeTableRecords($hidden);
        Livewire::test(NewCases::class)->assertCanSeeTableRecords([$caseA])->assertCanNotSeeTableRecords([$caseB]);
        Livewire::test(PlansToApprove::class)
            ->assertCanSeeTableRecords([$new, $changed])->assertCanNotSeeTableRecords([$approved, $inactive])
            ->callTableAction('approve', $new)->assertHasNoTableActionErrors()
            ->assertCanNotSeeTableRecords([$new->fresh()]);
        $this->assertSame($this->engineer->id, $new->fresh()->approved_by);
    }

    #[Test]
    public function the_engineer_follows_health_cases_without_handling_them(): void
    {
        $case = $this->healthCase($this->farmA);

        $this->openPanel();
        $gate = Gate::forUser($this->engineer);
        $this->assertTrue($gate->allows('view', $case));
        foreach (['update', 'examine', 'prescribe'] as $ability) {
            $this->assertFalse($gate->allows($ability, $case), $ability);
        }
    }
}

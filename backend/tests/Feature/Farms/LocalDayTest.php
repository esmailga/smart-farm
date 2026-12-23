<?php

namespace Tests\Feature\Farms;

use App\Domains\Access\Enums\Role;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\GrowthStage;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Plant;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Tasks\Enums\TaskKind;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use App\Support\LocalDay;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** At 1:30 AM in Yemen the server's UTC clock still shows the day before. Dates go by the farm's day. */
class LocalDayTest extends TestCase
{
    private const TODAY = '2026-08-11';

    private Organization $organization;

    private Farm $farm;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create();
        $this->farm = $this->farmFor($this->organization);
        $this->subscribe($this->farm, addonCodes: ['fruit_tracking'], attributes: ['starts_at' => '2026-08-01', 'ends_at' => '2026-09-01']);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner);
        $this->travelTo(CarbonImmutable::parse(self::TODAY.' 01:30', 'Asia/Aden')->utc());
    }

    private function send(string $path, array $data): TestResponse
    {
        return $this->actingAs($this->owner)->postJson("/farms/{$this->farm->id}{$path}", $data);
    }

    #[Test]
    public function work_done_after_midnight_is_recorded_on_the_new_day_and_never_on_the_next(): void
    {
        $this->assertSame('2026-08-10', now()->toDateString());
        $this->assertSame(self::TODAY, $this->farm->today()->toDateString());
        $this->assertSame(self::TODAY, $this->organization->today()->toDateString());

        $mango = Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', 'mango')->firstOrFail();
        $stage = GrowthStage::query()->where('crop_id', $mango->id)->where('bbch_code', '6')->firstOrFail();
        $store = $this->organization->run(fn () => Warehouse::query()->create(['name' => 'Store', 'farm_id' => $this->farm->id]));
        $place = ['longitude' => 44.2, 'latitude' => 15.35, 'crop_id' => $mango->id];
        $plant = $this->send('/plants', [...$place, 'planted_at' => self::TODAY])->assertCreated()->json('plant.id');
        $this->send('/plants', [...$place, 'planted_at' => '2026-08-12'])->assertUnprocessable()->assertJsonValidationErrors('planted_at');

        $forms = [
            ["/plants/{$plant}/notes", 'observed_on', ['body' => 'Watered late']],
            ['/stage-observations', 'observed_on', ['plant_ids' => [$plant], 'growth_stage_id' => $stage->id]],
            ['/harvests', 'harvested_on', ['plant_ids' => [$plant], 'lots' => [['quantity' => 5, 'unit' => 'kg', 'warehouse_id' => $store->id]]]],
            ["/plants/{$plant}/fruit-counts", 'counted_on', ['stage' => 'fruit_set', 'count' => 12]],
        ];
        foreach ($forms as [$path, $field, $data]) {
            $this->send($path, [...$data, $field => '2026-08-12'])->assertUnprocessable()->assertJsonValidationErrors($field);
            $this->send($path, [...$data, $field => self::TODAY])->assertCreated();
        }
        $this->assertSame(self::TODAY, Plant::query()->withoutGlobalScopes()->findOrFail($plant)->planted_at->toDateString());
    }

    #[Test]
    public function the_page_tells_the_browser_whose_clock_to_use(): void
    {
        $this->farm->update(['timezone' => 'Asia/Dubai']);
        $this->actingAs($this->owner)->get("/farms/{$this->farm->id}/harvests")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('timezone', 'Asia/Dubai')->where('period.to', self::TODAY));
        $this->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page->where('timezone', 'Asia/Aden'));
    }

    #[Test]
    public function a_task_is_late_as_soon_as_its_day_is_over_on_the_farm(): void
    {
        $task = $this->organization->run(fn () => Task::query()->create([
            'farm_id' => $this->farm->id, 'title' => 'Prune', 'kind' => TaskKind::General, 'due_on' => '2026-08-10', 'created_by' => $this->owner->id,
        ]));
        $this->assertTrue($task->isOverdue());
        $task->update(['due_on' => self::TODAY]);
        $this->assertFalse($task->isOverdue());
    }

    #[Test]
    public function an_earlier_day_counts_from_its_noon(): void
    {
        $this->assertSame('2026-08-10 22:30', LocalDay::moment(self::TODAY, 'Asia/Aden')->format('Y-m-d H:i'));
        $this->assertSame('2026-08-09 09:00', LocalDay::moment('2026-08-09', 'Asia/Aden')->format('Y-m-d H:i'));
    }
}

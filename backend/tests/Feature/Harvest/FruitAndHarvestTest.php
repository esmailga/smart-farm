<?php

namespace Tests\Feature\Harvest;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\Role;
use App\Domains\Billing\Models\Addon;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Harvest\Enums\HarvestPlanStatus;
use App\Domains\Harvest\Models\Fruit;
use App\Domains\Harvest\Models\HarvestPlan;
use App\Domains\Inventory\Enums\MovementType;
use App\Domains\Inventory\Models\Harvest;
use App\Domains\Inventory\Models\HarvestLot;
use App\Domains\Inventory\Models\InventoryBalance;
use App\Domains\Inventory\Models\StockMovement;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Reference\Models\Unit;
use App\Domains\Tasks\Enums\TaskKind;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tenancy\Models\Membership;
use App\Domains\Tenancy\Models\Organization;
use App\Domains\Tenancy\Services\Members;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FruitAndHarvestTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $owner;

    private User $worker;

    private User $viewer;

    private LandUnit $block;

    private Warehouse $store;

    /** @var list<string> */
    private array $mangoes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create(['default_locale' => 'ar', 'currency' => 'YER']);
        $this->farm = $this->farmFor($this->organization);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner);
        $this->worker = $this->memberOf($this->organization, Role::Supervisor);
        $this->viewer = $this->memberOf($this->organization, Role::Viewer);
        foreach ([$this->worker, $this->viewer] as $user) {
            $this->farm->users()->attach($user->id, ['id' => (string) Str::uuid7()]);
        }
        $workerMembership = Membership::query()
            ->where('organization_id', $this->organization->id)
            ->where('user_id', $this->worker->id)
            ->firstOrFail();
        app(Members::class)->savePermissions($workerMembership, [
            Permission::HarvestsPlan->value => ['allowed' => false],
        ], $this->owner);
        tenancy()->initialize($this->organization);
        $this->block = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'قطعة المانجو']);
        for ($i = 1; $i <= 10; $i++) {
            $this->mangoes[] = Plant::query()->create([
                'farm_id' => $this->farm->id, 'land_unit_id' => $this->block->id, 'crop_id' => $this->crop('mango')->id,
                'row_no' => 1, 'position_no' => $i,
            ])->id;
        }
        $this->store = Warehouse::query()->create(['name' => 'مخزن المزرعة', 'farm_id' => $this->farm->id]);
        tenancy()->end();
    }

    private function crop(string $code): Crop
    {
        return Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->firstOrFail();
    }

    private ?Subscription $subscription = null;

    private function withFruitTracking(): void
    {
        $this->withAddon('fruit_tracking');
    }

    /** One subscription per farm; add-ons are added to it. */
    private function withAddon(string $code): void
    {
        $this->subscription ??= $this->subscribe($this->farm);
        $this->subscription->addons()->attach(Addon::query()->where('code', $code)->value('id'), ['id' => (string) Str::uuid7()]);
        app(Entitlements::class)->flush();
    }

    /** A block of another crop with a few plants. */
    private function blockOf(string $crop, int $plants, string $name): LandUnit
    {
        tenancy()->initialize($this->organization);
        $unit = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => $name]);
        for ($i = 0; $i < $plants; $i++) {
            Plant::query()->create(['farm_id' => $this->farm->id, 'land_unit_id' => $unit->id, 'crop_id' => $this->crop($crop)->id]);
        }
        tenancy()->end();

        return $unit;
    }

    private function url(string $path): string
    {
        return "/farms/{$this->farm->id}/{$path}";
    }

    #[Test]
    public function fruit_counts_come_with_the_fruit_tracking_add_on(): void
    {
        $this->actingAs($this->owner);
        $body = ['stage' => 'fruit_set', 'counted_on' => now()->toDateString(), 'count' => 120];
        $this->postJson($this->url("plants/{$this->mangoes[0]}/fruit-counts"), $body)->assertForbidden();
        $this->get($this->url('fruit'))->assertForbidden();

        $this->withFruitTracking();
        $this->postJson($this->url("plants/{$this->mangoes[0]}/fruit-counts"), $body)->assertCreated()->assertJsonPath('count.estimated_total', 120);

        // Workers count; viewers only look.
        $this->actingAs($this->worker)->postJson($this->url("plants/{$this->mangoes[1]}/fruit-counts"), $body)->assertCreated();
        $entry = collect($this->getJson($this->url("plants/{$this->mangoes[1]}/timeline"))->json('timeline'))->firstWhere('type', 'fruit_count');
        $this->assertSame(120, $entry['count']);
        $this->assertFalse($entry['sampled']);
        $this->actingAs($this->viewer)->postJson($this->url("plants/{$this->mangoes[1]}/fruit-counts"), $body)->assertForbidden();
        $this->actingAs($this->viewer)->get($this->url('fruit'))->assertOk();
    }

    #[Test]
    public function a_sampled_count_is_averaged_and_scaled_to_every_plant_of_the_area(): void
    {
        $this->withFruitTracking();
        $this->actingAs($this->worker);

        $samples = $this->getJson($this->url("land-units/{$this->block->id}/sample-plants?size=3"))->assertOk();
        $this->assertSame(10, $samples->json('total'));
        $this->assertCount(3, $samples->json('plants'));

        $ids = array_column($samples->json('plants'), 'id');
        $this->postJson($this->url('fruit-counts'), [
            'land_unit_id' => $this->block->id, 'stage' => 'young', 'method' => 'sampled', 'counted_on' => now()->toDateString(),
            'samples' => [['plant_id' => $ids[0], 'count' => 10], ['plant_id' => $ids[1], 'count' => 20], ['plant_id' => $ids[2], 'count' => 30]],
        ])->assertCreated()
            ->assertJsonPath('count.estimated_total', 200)   // average 20 × 10 plants
            ->assertJsonPath('count.plants_total', 10)
            ->assertJsonPath('count.sample_size', 3);

        // A sample plant's history shows its own count.
        $this->actingAs($this->owner);
        $timeline = $this->getJson($this->url("plants/{$ids[1]}/timeline"))->json('timeline');
        $entry = collect($timeline)->firstWhere('type', 'fruit_count');
        $this->assertSame(20, $entry['count']);
        $this->assertTrue($entry['sampled']);

        // A quick estimate for the whole area is kept as typed.
        $this->postJson($this->url('fruit-counts'), [
            'land_unit_id' => $this->block->id, 'stage' => 'mature', 'method' => 'estimated', 'counted_on' => now()->toDateString(), 'estimated_total' => 1500,
        ])->assertCreated()->assertJsonPath('count.estimated_total', 1500);

        // Plants from another area cannot be samples.
        $other = $this->blockOf('mango', 1, 'أخرى');
        $stranger = Plant::query()->withoutGlobalScopes()->where('land_unit_id', $other->id)->value('id');
        $this->postJson($this->url('fruit-counts'), [
            'land_unit_id' => $this->block->id, 'stage' => 'young', 'method' => 'sampled', 'counted_on' => now()->toDateString(),
            'samples' => [['plant_id' => $stranger, 'count' => 5]],
        ])->assertUnprocessable()->assertJsonValidationErrors('samples');
    }

    #[Test]
    public function potatoes_and_onions_are_counted_but_qat_is_harvested_by_cuts(): void
    {
        $this->withFruitTracking();
        $this->actingAs($this->owner);
        $potato = $this->blockOf('potato', 4, 'بطاطس');
        $qat = $this->blockOf('qat', 4, 'قات');

        $body = ['stage' => 'mature', 'method' => 'estimated', 'counted_on' => now()->toDateString(), 'estimated_total' => 400];
        $this->postJson($this->url('fruit-counts'), ['land_unit_id' => $potato->id, ...$body])->assertCreated();
        $this->postJson($this->url('fruit-counts'), ['land_unit_id' => $qat->id, ...$body])
            ->assertUnprocessable()->assertJsonValidationErrors('crop_id');

        $qatPlant = Plant::query()->withoutGlobalScopes()->where('land_unit_id', $qat->id)->firstOrFail();
        $this->postJson($this->url("plants/{$qatPlant->id}/fruit-counts"), ['stage' => 'ripe', 'counted_on' => now()->toDateString(), 'count' => 3])
            ->assertUnprocessable();
        $this->postJson($this->url("plants/{$qatPlant->id}/fruits"), ['count' => 1])->assertUnprocessable();
    }

    #[Test]
    #[DataProvider('locales')]
    public function sample_fruits_are_tagged_measured_and_found_by_their_qr_code(string $locale): void
    {
        Storage::fake(config('filesystems.default'));
        $this->withFruitTracking();
        $this->actingAs($this->worker);

        $tagged = $this->postJson($this->url("plants/{$this->mangoes[0]}/fruits"), ['count' => 3, 'position' => 'الجهة الشمالية'])->assertCreated();
        $this->assertCount(3, $tagged->json('fruits'));
        $code = $tagged->json('fruits.0.tag_code');
        $this->assertMatchesRegularExpression('/^F[34679ACDEFGHJKMNPQRTWXY]{3}-[34679ACDEFGHJKMNPQRTWXY]{4}$/', $code);
        $fruit = Fruit::query()->withoutGlobalScopes()->where('tag_code', $code)->firstOrFail();

        $this->post($this->url("fruits/{$fruit->id}/measurements"), [
            'measured_on' => now()->subDays(7)->toDateString(), 'diameter_mm' => 55, 'weight_g' => 300,
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->post($this->url("fruits/{$fruit->id}/measurements"), [
            'measured_on' => now()->toDateString(), 'diameter_mm' => 70, 'weight_g' => 400, 'brix' => 14.5, 'colour' => 'breaking',
            'photo' => UploadedFile::fake()->image('fruit.jpg'),
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->postJson($this->url("fruits/{$fruit->id}/measurements"), ['measured_on' => now()->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('measurement');

        // Scanning the tag opens the fruit, and the page shows its readings.
        $this->get("/t/{$code}")->assertRedirect(route('farms.fruits.show', ['farm' => $this->farm, 'fruit' => $fruit->id]));
        $page = $this->get($this->url("fruits/{$fruit->id}?lang={$locale}"))->assertOk();
        $props = $page->viewData('page')['props'];
        $this->assertSame('Fruit/Show', $page->viewData('page')['component']);
        $this->assertCount(2, $props['measurements']);
        $this->assertEquals(400, $props['measurements'][0]['weight_g']);
        $this->assertNotNull($props['measurements'][0]['photo_url']);
        $this->get($props['measurements'][0]['photo_url'])->assertOk();

        $this->patchJson($this->url("fruits/{$fruit->id}"), ['status' => 'harvested'])->assertOk()->assertJsonPath('fruit.status', 'harvested');

        $labels = $this->get($this->url("fruit/labels?plant={$this->mangoes[0]}&lang={$locale}"))->assertOk();
        $this->assertCount(2, $labels->viewData('page')['props']['labels']); // the picked one is left out
        $this->get($this->url("fruit?lang={$locale}"))->assertOk();
        $card = $this->get($this->url("plants/{$this->mangoes[0]}?lang={$locale}"))->assertOk()->viewData('page')['props'];
        $this->assertCount(3, $card['fruit']['fruits']);
    }

    #[Test]
    public function a_plan_expects_yield_from_the_fruit_count_and_sends_the_crew_a_task(): void
    {
        $this->withFruitTracking();
        $this->actingAs($this->owner);

        // 200 fruit in the block, sample fruits weigh 250 g on average → 50 kg expected.
        $this->postJson($this->url('fruit-counts'), [
            'land_unit_id' => $this->block->id, 'stage' => 'mature', 'method' => 'estimated', 'counted_on' => now()->toDateString(), 'estimated_total' => 200,
        ])->assertCreated();
        $fruits = $this->postJson($this->url("plants/{$this->mangoes[0]}/fruits"), ['count' => 2])->json('fruits');
        $this->postJson($this->url("fruits/{$fruits[0]['id']}/measurements"), ['measured_on' => now()->toDateString(), 'weight_g' => 200])->assertCreated();
        $this->postJson($this->url("fruits/{$fruits[1]['id']}/measurements"), ['measured_on' => now()->toDateString(), 'weight_g' => 300])->assertCreated();

        $planId = $this->postJson($this->url('harvest-plans'), [
            'land_unit_id' => $this->block->id, 'planned_on' => now()->addWeek()->toDateString(), 'crew' => [$this->worker->id],
        ])->assertCreated()->assertJsonPath('plan.expected_kg', 50)->json('plan.id');

        $plan = HarvestPlan::query()->withoutGlobalScopes()->findOrFail($planId);
        $this->assertSame('fruit_count', $plan->expected_source);
        $task = Task::query()->withoutGlobalScopes()->findOrFail($plan->task_id);
        $this->assertSame(TaskKind::Harvest, $task->kind);
        $this->assertSame([$this->worker->id], $task->assignees()->pluck('user_id')->all());

        // Workers cannot plan.
        $this->actingAs($this->worker)->postJson($this->url('harvest-plans'), ['land_unit_id' => $this->block->id, 'planned_on' => now()->toDateString()])->assertForbidden();

        // The worker logs the harvest against the plan: plan done, task done.
        $this->postJson($this->url('harvests'), [
            'harvested_on' => now()->toDateString(), 'land_unit_id' => $this->block->id, 'harvest_plan_id' => $planId,
            'lots' => [['quantity' => 46, 'unit' => 'kg', 'warehouse_id' => $this->store->id]],
        ])->assertCreated();
        $this->assertSame(HarvestPlanStatus::Done, $plan->fresh()->status);
        $this->assertSame(TaskStatus::Done, $task->fresh()->status);

        // Yield: 46 kg against 50 expected; per tree only with Advanced Analytics.
        $this->actingAs($this->owner);
        $report = $this->get($this->url('harvests/yield'))->assertOk()->viewData('page')['props']['report'];
        $row = collect($report['rows'])->firstWhere('land_unit_id', $this->block->id);
        $this->assertEquals(46, $row['kg']);
        $this->assertEquals(50, $row['expected_kg']);
        $this->assertEquals(-8.0, $row['difference_pct']);
        $this->assertNull($row['kg_per_plant']);

        $this->withAddon('advanced_analytics');
        $row = collect($this->get($this->url('harvests/yield'))->viewData('page')['props']['report']['rows'])->firstWhere('land_unit_id', $this->block->id);
        $this->assertEquals(4.6, $row['kg_per_plant']);
    }

    #[Test]
    public function qat_cuts_are_numbered_repeat_on_their_interval_and_sell_by_the_bundle(): void
    {
        $this->actingAs($this->owner);
        $qat = $this->blockOf('qat', 5, 'قات أرحبي');

        // A bundle is half a kilo unless the organization sets its own size.
        $this->assertEquals(0.5, (float) Unit::query()->whereNull('organization_id')->where('code', 'qat_bundle')->value('to_base_factor'));

        $planId = $this->postJson($this->url('harvest-plans'), [
            'land_unit_id' => $qat->id, 'planned_on' => now()->toDateString(), 'expected_kg' => 40, 'repeat_every_days' => 40,
        ])->assertCreated()->json('plan.id');

        $first = $this->postJson($this->url('harvests'), [
            'harvested_on' => now()->toDateString(), 'land_unit_id' => $qat->id, 'harvest_plan_id' => $planId, 'flush_trigger' => 'irrigation',
            'lots' => [['quantity' => 80, 'unit' => 'qat_bundle', 'warehouse_id' => $this->store->id, 'sold_to' => 'المقوّت علي', 'sale_price' => 160000]],
        ])->assertCreated()->json('harvest.id');

        $harvest = Harvest::query()->withoutGlobalScopes()->findOrFail($first);
        $this->assertSame(1, $harvest->cut_number);
        $this->assertSame('irrigation', $harvest->flush_trigger->value);
        $lot = HarvestLot::query()->withoutGlobalScopes()->where('harvest_id', $first)->firstOrFail();
        $this->assertEquals(40, (float) $lot->quantity_base);

        // Sold straight to the trader: nothing left in stock, and the lot page shows the sale.
        $sale = StockMovement::query()->withoutGlobalScopes()->where('harvest_lot_id', $lot->id)->where('type', MovementType::Sale)->firstOrFail();
        $this->assertSame('المقوّت علي', $sale->counterparty);
        $this->assertEquals(160000, (float) $sale->total_price);
        $lotPage = $this->get($this->url("lots/{$lot->id}"))->assertOk()->viewData('page')['props'];
        $this->assertEquals(0, $lotPage['lot']['remaining_kg']);
        $this->assertCount(2, $lotPage['movements']);

        // The next cut is planned 40 days on.
        $next = HarvestPlan::query()->withoutGlobalScopes()->where('farm_id', $this->farm->id)->where('status', 'planned')->firstOrFail();
        $this->assertSame(now()->addDays(40)->toDateString(), $next->planned_on->toDateString());
        $this->assertEquals(40, (float) $next->expected_kg);

        $second = $this->postJson($this->url('harvests'), [
            'harvested_on' => now()->toDateString(), 'land_unit_id' => $qat->id,
            'lots' => [['quantity' => 20, 'unit' => 'kg', 'warehouse_id' => $this->store->id]],
        ])->assertCreated()->json('harvest.id');
        $this->assertSame(2, Harvest::query()->withoutGlobalScopes()->findOrFail($second)->cut_number);

        $row = collect($this->get($this->url('harvests/yield'))->viewData('page')['props']['report']['rows'])->firstWhere('land_unit_id', $qat->id);
        $this->assertEquals(60, $row['kg']);
        $this->assertSame(2, $row['cuts']);
    }

    #[Test]
    public function a_harvest_logged_by_mistake_is_cancelled_and_its_stock_taken_out(): void
    {
        $this->actingAs($this->owner);
        $id = $this->postJson($this->url('harvests'), [
            'harvested_on' => now()->toDateString(), 'plant_ids' => [$this->mangoes[0]],
            'lots' => [['quantity' => 30, 'unit' => 'kg', 'warehouse_id' => $this->store->id]],
        ])->assertCreated()->json('harvest.id');
        $harvest = Harvest::query()->withoutGlobalScopes()->findOrFail($id);
        $lot = HarvestLot::query()->withoutGlobalScopes()->where('harvest_id', $id)->firstOrFail();

        // Correcting the weight records the difference.
        $this->postJson($this->url("lots/{$lot->id}/correct"), ['quantity' => 28, 'unit' => 'kg', 'reason' => 'وزن الميزان'])->assertOk();
        $this->assertEquals(28, (float) $lot->fresh()->quantity_base);
        $balance = fn () => (float) InventoryBalance::query()->withoutGlobalScopes()->where('item_id', $lot->item_id)->value('quantity_base');
        $this->assertEquals(28, $balance());

        // Workers cannot cancel; a reason is needed.
        $this->actingAs($this->worker)->postJson($this->url("harvests/{$id}/cancel"), ['reason' => 'خطأ'])->assertForbidden();
        $this->actingAs($this->owner)->postJson($this->url("harvests/{$id}/cancel"), [])->assertUnprocessable();
        $this->postJson($this->url("harvests/{$id}/cancel"), ['reason' => 'سُجّل مرتين'])->assertOk();

        $this->assertNotNull($harvest->fresh()->cancelled_at);
        $this->assertEquals(0, $balance());
        $props = $this->get($this->url('harvests'))->viewData('page')['props'];
        $this->assertSame([], $props['summary']['crops']);
        $this->assertTrue($props['harvests'][0]['cancelled']);
        $this->postJson($this->url("harvests/{$id}/cancel"), ['reason' => 'مرة أخرى'])->assertUnprocessable();
    }

    #[Test]
    public function a_lot_partly_sold_cannot_be_cancelled_or_oversold(): void
    {
        $this->actingAs($this->owner);
        $id = $this->postJson($this->url('harvests'), [
            'harvested_on' => now()->toDateString(), 'plant_ids' => [$this->mangoes[0], $this->mangoes[1]],
            'lots' => [['quantity' => 50, 'unit' => 'kg', 'warehouse_id' => $this->store->id]],
        ])->assertCreated()->json('harvest.id');
        $lot = HarvestLot::query()->withoutGlobalScopes()->where('harvest_id', $id)->firstOrFail();

        $this->postJson($this->url("lots/{$lot->id}/out"), ['type' => 'sale', 'quantity' => 30, 'unit' => 'kg', 'counterparty' => 'سوق صنعاء', 'total_price' => 45000])->assertCreated();
        $this->postJson($this->url("lots/{$lot->id}/out"), ['type' => 'spoilage', 'quantity' => 25, 'unit' => 'kg'])
            ->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->postJson($this->url("lots/{$lot->id}/out"), ['type' => 'purchase', 'quantity' => 1, 'unit' => 'kg'])->assertUnprocessable();
        $this->postJson($this->url("lots/{$lot->id}/correct"), ['quantity' => 10, 'unit' => 'kg'])->assertUnprocessable();
        $this->postJson($this->url("harvests/{$id}/cancel"), ['reason' => 'خطأ'])->assertUnprocessable()->assertJsonValidationErrors('harvest');

        $page = $this->get($this->url("lots/{$lot->id}"))->assertOk()->viewData('page')['props'];
        $this->assertEquals(20, $page['lot']['remaining_kg']);
        $this->assertCount(2, $page['plants']);
        $this->assertSame('سوق صنعاء', $page['movements'][1]['counterparty']);

        // Viewers see the lot but cannot move it.
        $this->actingAs($this->viewer)->get($this->url("lots/{$lot->id}"))->assertOk();
        $this->actingAs($this->viewer)->postJson($this->url("lots/{$lot->id}/out"), ['type' => 'sale', 'quantity' => 1, 'unit' => 'kg'])->assertForbidden();
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_harvest_fruit_and_yield_pages_render(string $locale): void
    {
        $this->withFruitTracking();
        $this->actingAs($this->owner);
        $this->postJson($this->url('harvest-plans'), ['land_unit_id' => $this->block->id, 'planned_on' => now()->toDateString(), 'expected_kg' => 100])->assertCreated();

        $harvests = $this->get($this->url("harvests?lang={$locale}"))->assertOk();
        $props = $harvests->viewData('page')['props'];
        $this->assertCount(1, $props['plans']);
        $this->assertTrue($props['can']['plan']);
        $this->assertContains('fruit', array_column($props['farmNav']['links'], 'key'));
        $this->assertSame('Harvests/Yield', $this->get($this->url("harvests/yield?lang={$locale}"))->assertOk()->viewData('page')['component']);
        $this->assertSame('Fruit/Index', $this->get($this->url("fruit?lang={$locale}"))->assertOk()->viewData('page')['component']);

        // The map offers counting, and the harvest dialog offers the plan.
        $map = $this->get($this->url("map?lang={$locale}"))->assertOk()->viewData('page')['props'];
        $this->assertTrue($map['can']['fruit']);
        $this->assertCount(1, $map['options']['harvest']['plans']);
        $this->assertContains('qat_bundle', array_column($map['options']['harvest']['units'], 'value'));
        $this->assertSame('leaf', collect($map['options']['crops'])->firstWhere('code', 'qat')['harvest_part']);
    }

    #[Test]
    public function every_page_has_links_for_its_side_panel(): void
    {
        $this->farmFor($this->farm->organization()->firstOrFail(), ['name' => 'Not theirs']);
        $foreign = $this->farmFor(Organization::factory()->create());
        foreach ([$this->owner, $this->worker, $this->viewer] as $user) {
            $this->actingAs($user);
            $props = $this->get($this->url('map'))->assertOk()->viewData('page')['props'];
            $this->assertSame('map', $props['farmNav']['active']);
            $this->assertNull($props['homeNav']);
            foreach (['/dashboard', '/farms'] as $page) {
                $props = $this->get($page)->assertOk()->viewData('page')['props'];
                $this->assertNull($props['farmNav']);
                $farms = collect($props['homeNav']['farms'])->keyBy('id');
                $this->assertContains('map', array_column($farms[$this->farm->id]['links'], 'key'));
                $this->assertFalse($farms->has($foreign->id));
                $this->assertCount($user->is($this->owner) ? 2 : 1, $farms);
            }
        }
        $this->actingAs(User::factory()->platformAdmin()->create())->get('/farms')->assertInertia(fn ($page) => $page->has('homeNav.farms', 0));
        auth()->logout();
        $this->get('/login')->assertInertia(fn ($page) => $page->where('homeNav', null));
    }
}

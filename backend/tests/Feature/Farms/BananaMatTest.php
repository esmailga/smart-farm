<?php

namespace Tests\Feature\Farms;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\Role;
use App\Domains\Billing\Models\Addon;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Enums\StemRemovalReason;
use App\Domains\Farms\Enums\StemRole;
use App\Domains\Farms\Enums\StemStage;
use App\Domains\Farms\Models\Desuckering;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Models\PlantStem;
use App\Domains\Harvest\Models\FruitCount;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Inventory\Models\Harvest;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Tasks\Enums\TaskKind;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tenancy\Models\Membership;
use App\Domains\Tenancy\Models\Organization;
use App\Domains\Tenancy\Services\Members;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Banana grows in mats: one mapped plant carries up to 4 stems (mother, daughter,
 * granddaughter, follower). Each stem bears one bunch and is cut; the next moves up.
 */
class BananaMatTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $owner;

    private User $worker;

    private User $viewer;

    private LandUnit $block;

    private Warehouse $store;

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
            Permission::TasksManage->value => ['allowed' => false],
        ], $this->owner);
        tenancy()->initialize($this->organization);
        $this->block = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'حوض الموز']);
        $this->store = Warehouse::query()->create(['name' => 'مخزن المزرعة', 'farm_id' => $this->farm->id]);
        tenancy()->end();
    }

    private function crop(string $code): Crop
    {
        return Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->firstOrFail();
    }

    private function url(string $path): string
    {
        return "/farms/{$this->farm->id}/{$path}";
    }

    /** A banana mat placed on the map the way people place one. */
    private function banana(float $lon = 44.2): string
    {
        return $this->actingAs($this->owner)->postJson($this->url('plants'), [
            'longitude' => $lon, 'latitude' => 15.3, 'crop_id' => $this->crop('banana')->id,
            'land_unit_id' => $this->block->id, 'planted_at' => '2026-01-10',
        ])->assertCreated()->json('plant.id');
    }

    /** @return Collection<int, PlantStem> */
    private function standing(string $plantId)
    {
        return PlantStem::query()->withoutGlobalScopes()->where('plant_id', $plantId)->whereNull('removed_on')->orderBy('number')->get();
    }

    private function role(string $plantId, int $number): ?StemRole
    {
        return PlantStem::query()->withoutGlobalScopes()->where('plant_id', $plantId)->where('number', $number)->firstOrFail()->role;
    }

    private function stemId(string $plantId, int $number): string
    {
        return PlantStem::query()->withoutGlobalScopes()->where('plant_id', $plantId)->where('number', $number)->value('id');
    }

    #[Test]
    public function banana_grows_in_mats_of_up_to_four_stems_and_a_new_mat_starts_with_its_mother(): void
    {
        $this->assertSame(4, $this->crop('banana')->max_stems);
        $this->assertNull($this->crop('mango')->max_stems);

        $mat = $this->banana();
        $stems = $this->standing($mat);
        $this->assertCount(1, $stems);
        $this->assertSame(StemRole::Mother, $stems[0]->role);
        $this->assertSame('2026-01-10', $stems[0]->appeared_on->toDateString(), 'dated from the planting');

        // A mango has no stems and cannot get one.
        $mango = $this->postJson($this->url('plants'), ['longitude' => 44.3, 'latitude' => 15.3, 'crop_id' => $this->crop('mango')->id])->json('plant.id');
        $this->assertCount(0, $this->standing($mango));
        $this->postJson($this->url("plants/{$mango}/stems"), [])->assertUnprocessable()->assertJsonValidationErrors('stem');
        $card = $this->get($this->url("plants/{$mango}"))->assertOk()->viewData('page')['props'];
        $this->assertNull($card['stems']);
        $this->assertNull($card['plant']['stems']);
    }

    #[Test]
    public function suckers_take_the_next_free_place_up_to_the_limit_and_workers_record_them(): void
    {
        $mat = $this->banana();

        // Workers record stems (they record growth stages); viewers do not.
        $this->actingAs($this->viewer)->postJson($this->url("plants/{$mat}/stems"), [])->assertForbidden();
        $this->actingAs($this->worker);
        $this->postJson($this->url("plants/{$mat}/stems"), ['sucker_type' => 'sword', 'appeared_on' => now()->subMonths(3)->toDateString()])->assertCreated();
        $this->postJson($this->url("plants/{$mat}/stems"), ['sucker_type' => 'sword'])->assertCreated();
        $stems = $this->postJson($this->url("plants/{$mat}/stems"), ['sucker_type' => 'water'])->assertCreated()->json('stems');

        $this->assertSame(['mother', 'daughter', 'granddaughter', 'follower'], array_column($stems['standing'], 'role'));
        $this->assertSame(4, $stems['max']);
        // A fifth stem is refused.
        $this->postJson($this->url("plants/{$mat}/stems"), [])->assertUnprocessable()->assertJsonValidationErrors('stem');
        // A place held by another stem is refused when adding.
        $this->postJson($this->url("stems/{$this->stemId($mat, 4)}/remove"), ['reason' => 'desuckered', 'removed_on' => now()->toDateString()])->assertOk();
        $this->postJson($this->url("plants/{$mat}/stems"), ['role' => 'mother'])->assertUnprocessable()->assertJsonValidationErrors('role');

        // The map and the card show the mat.
        $props = collect($this->get($this->url('map/features'))->assertOk()->json('plants.features'))->firstWhere('properties.id', $mat)['properties'];
        $this->assertSame(3, $props['stems']);
        $this->assertSame(0, $props['bunches']);
        $panel = $this->getJson($this->url("plants/{$mat}/panel"))->assertOk()->json('plant.stems');
        $this->assertSame(['max' => 4, 'standing' => 3, 'with_bunch' => 0], $panel);
    }

    #[Test]
    public function a_bunch_is_recorded_and_choosing_a_held_place_swaps_the_two_stems(): void
    {
        $mat = $this->banana();
        $this->actingAs($this->worker)->postJson($this->url("plants/{$mat}/stems"), [])->assertCreated();
        $mother = $this->stemId($mat, 1);

        $this->patchJson($this->url("stems/{$mother}"), ['stage' => 'bunch_emerged', 'hands' => 9, 'fingers' => 140])->assertOk();
        $stem = PlantStem::query()->withoutGlobalScopes()->findOrFail($mother);
        $this->assertSame(StemStage::BunchEmerged, $stem->stage);
        $this->assertNotNull($stem->bunch_emerged_on, 'the day is filled in when not given');
        $this->assertSame(9, $stem->hands);
        // Harvested is set by logging a harvest only.
        $this->patchJson($this->url("stems/{$mother}"), ['stage' => 'harvested'])->assertUnprocessable();

        $this->patchJson($this->url("stems/{$this->stemId($mat, 2)}"), ['role' => 'mother'])->assertOk();
        $this->assertSame(StemRole::Daughter, $this->role($mat, 1));
        $this->assertSame(StemRole::Mother, $this->role($mat, 2));
    }

    #[Test]
    #[DataProvider('locales')]
    public function harvesting_the_mothers_bunch_cuts_it_moves_the_others_up_and_cancelling_puts_it_back(string $locale): void
    {
        $this->owner->forceFill(['locale' => $locale])->save();
        $mat = $this->banana();
        $this->actingAs($this->owner);
        $this->postJson($this->url("plants/{$mat}/stems"), [])->assertCreated();
        $this->postJson($this->url("plants/{$mat}/stems"), [])->assertCreated();
        $mother = $this->stemId($mat, 1);
        $this->patchJson($this->url("stems/{$mother}"), ['stage' => 'ready', 'bunch_emerged_on' => now()->subMonths(3)->toDateString(), 'hands' => 8])->assertOk();

        // A stem of another mat cannot be named.
        $other = $this->banana(44.21);
        $this->postJson($this->url('harvests'), [
            'harvested_on' => now()->toDateString(), 'plant_ids' => [$mat],
            'stems' => [['id' => $this->stemId($other, 1)]],
            'lots' => [['quantity' => 22, 'unit' => 'kg', 'warehouse_id' => $this->store->id]],
        ])->assertUnprocessable()->assertJsonValidationErrors('stems.0.id');

        $id = $this->postJson($this->url('harvests'), [
            'harvested_on' => now()->toDateString(), 'plant_ids' => [$mat],
            'stems' => [['id' => $mother, 'bunch_weight_kg' => 22.5]],
            'lots' => [['quantity' => 22.5, 'unit' => 'kg', 'warehouse_id' => $this->store->id]],
        ])->assertCreated()->json('harvest.id');

        $cut = PlantStem::query()->withoutGlobalScopes()->findOrFail($mother);
        $this->assertSame(StemStage::Harvested, $cut->stage);
        $this->assertSame(StemRemovalReason::Harvested, $cut->removal_reason);
        $this->assertSame($id, $cut->harvest_id);
        $this->assertEquals(22.5, (float) $cut->bunch_weight_kg);
        $this->assertSame(StemRole::Mother, $this->role($mat, 2), 'the daughter becomes the mother');
        $this->assertSame(StemRole::Daughter, $this->role($mat, 3));

        // The card offers to undo the move and lists the cut stem; the history tells it.
        $card = $this->get($this->url("plants/{$mat}"))->viewData('page')['props'];
        $this->assertTrue($card['stems']['can_undo']);
        $this->assertSame($mother, $card['stems']['removed'][0]['id']);
        $texts = collect($card['timeline'])->where('type', 'stem')->pluck('text');
        $this->assertContains(__('messages.stem_history_harvested_kg', ['stem' => __('messages.stem_number', ['number' => 1], $locale), 'kg' => 22.5], $locale), $texts);

        // A harvested stem cannot be put back by hand.
        $this->postJson($this->url("stems/{$mother}/restore"))->assertUnprocessable();

        // Cancelling the harvest puts the mother back and the others back in their places.
        $this->postJson($this->url("harvests/{$id}/cancel"), ['reason' => 'سُجّل خطأ'])->assertOk();
        $this->assertSame(StemRole::Mother, $this->role($mat, 1));
        $this->assertSame(StemRole::Daughter, $this->role($mat, 2));
        $this->assertSame(StemRole::Granddaughter, $this->role($mat, 3));
        $back = PlantStem::query()->withoutGlobalScopes()->findOrFail($mother);
        $this->assertNull($back->removed_on);
        $this->assertSame(StemStage::Ready, $back->stage);
    }

    /** @return array<string, array{string}> */
    public static function locales(): array
    {
        return ['Arabic' => ['ar'], 'English' => ['en']];
    }

    #[Test]
    public function a_harvest_of_many_mats_closes_the_bunch_stem_on_each(): void
    {
        $mats = [$this->banana(), $this->banana(44.21), $this->banana(44.22)];
        $this->actingAs($this->owner);
        foreach ($mats as $mat) {
            $this->postJson($this->url("plants/{$mat}/stems"), [])->assertCreated();
        }
        $this->patchJson($this->url("stems/{$this->stemId($mats[0], 1)}"), ['stage' => 'ready'])->assertOk();
        // On the second mat the daughter carries the bunch.
        $this->patchJson($this->url("stems/{$this->stemId($mats[1], 2)}"), ['stage' => 'bunch_emerged'])->assertOk();
        // The third mat has no bunch: nothing on it changes.

        $this->postJson($this->url('harvests'), [
            'harvested_on' => now()->toDateString(), 'plant_ids' => $mats, 'bunch_stems' => true,
            'lots' => [['quantity' => 60, 'unit' => 'kg', 'warehouse_id' => $this->store->id]],
        ])->assertCreated();

        $this->assertCount(1, $this->standing($mats[0]));
        $this->assertSame(StemRole::Mother, $this->role($mats[0], 2));
        $this->assertCount(1, $this->standing($mats[1]));
        $this->assertSame(StemRole::Mother, $this->role($mats[1], 1), 'the mother stays: only the daughter was cut');
        $this->assertCount(2, $this->standing($mats[2]));

        // Without the option a harvest leaves the stems alone.
        $this->postJson($this->url('harvests'), [
            'harvested_on' => now()->toDateString(), 'plant_ids' => [$mats[2]],
            'lots' => [['quantity' => 5, 'unit' => 'kg', 'warehouse_id' => $this->store->id]],
        ])->assertCreated();
        $this->assertCount(2, $this->standing($mats[2]));
    }

    #[Test]
    public function a_stem_taken_off_moves_the_others_up_and_the_move_can_be_undone(): void
    {
        $mat = $this->banana();
        $this->actingAs($this->worker);
        $this->postJson($this->url("plants/{$mat}/stems"), [])->assertCreated();
        $mother = $this->stemId($mat, 1);

        // Harvested is not a reason to pick by hand; a date in the future is refused.
        $this->postJson($this->url("stems/{$mother}/remove"), ['reason' => 'harvested', 'removed_on' => now()->toDateString()])->assertUnprocessable();
        $this->postJson($this->url("stems/{$mother}/remove"), ['reason' => 'toppled', 'removed_on' => now()->addDays(3)->toDateString()])->assertUnprocessable();

        $this->postJson($this->url("stems/{$mother}/remove"), ['reason' => 'toppled', 'removed_on' => now()->toDateString(), 'notes' => 'ريح قوية'])->assertOk();
        $this->assertSame(StemRole::Mother, $this->role($mat, 2));

        $this->postJson($this->url("plants/{$mat}/stems/undo"))->assertOk();
        $this->assertSame(StemRole::Daughter, $this->role($mat, 2));
        $this->postJson($this->url("plants/{$mat}/stems/undo"))->assertUnprocessable();

        // Taken off by mistake: put back in its old place.
        $this->postJson($this->url("stems/{$mother}/restore"))->assertOk();
        $this->assertSame(StemRole::Mother, $this->role($mat, 1));
        $this->assertCount(2, $this->standing($mat));
    }

    #[Test]
    public function desuckering_is_recorded_on_the_mats_and_the_next_round_repeats_as_a_task(): void
    {
        $mats = [$this->banana(), $this->banana(44.21)];
        $mango = $this->actingAs($this->owner)->postJson($this->url('plants'), ['longitude' => 44.3, 'latitude' => 15.3, 'crop_id' => $this->crop('mango')->id])->json('plant.id');

        // Only mats are recorded; a selection without mats is refused.
        $this->postJson($this->url('desuckerings'), ['plant_ids' => [$mango], 'done_on' => now()->toDateString()])->assertUnprocessable()->assertJsonValidationErrors('plant_ids');
        // Workers record a round but do not plan tasks.
        $this->actingAs($this->worker)->postJson($this->url('desuckerings'), [
            'plant_ids' => $mats, 'done_on' => now()->toDateString(), 'next_in_days' => 45,
        ])->assertForbidden();

        $result = $this->actingAs($this->owner)->postJson($this->url('desuckerings'), [
            'plant_ids' => [...$mats, $mango], 'done_on' => now()->toDateString(), 'removed_count' => 3,
            'next_in_days' => 45, 'land_unit_id' => $this->block->id, 'assignees' => [$this->worker->id],
        ])->assertCreated()->json();
        $this->assertSame(2, $result['recorded']);
        $this->assertSame(2, Desuckering::query()->withoutGlobalScopes()->count());

        $task = Task::query()->withoutGlobalScopes()->where('kind', TaskKind::Desuckering)->firstOrFail();
        $this->assertSame(45, $task->repeat_every_days);
        $this->assertSame($this->block->id, $task->land_unit_id);

        // Finishing the task opens the next round for the same worker, 45 days later.
        $this->actingAs($this->worker)->postJson($this->url("tasks/{$task->id}/complete"))->assertOk();
        $this->assertSame(TaskStatus::Done, $task->fresh()->status);
        $next = Task::query()->withoutGlobalScopes()->where('kind', TaskKind::Desuckering)->where('status', TaskStatus::Open)->firstOrFail();
        $this->assertSame(now($this->farm->timezone ?: config('app.timezone'))->addDays(45)->toDateString(), $next->due_on->toDateString());
        $this->assertSame([$this->worker->id], $next->assignees()->pluck('user_id')->all());

        // The mat's history shows the round.
        $card = $this->actingAs($this->owner)->get($this->url("plants/{$mats[0]}"))->viewData('page')['props'];
        $this->assertSame(3, $card['stems']['last_desuckering']['removed_count']);
        $this->assertContains(__('messages.desucker_history_count', ['count' => 3]), collect($card['timeline'])->pluck('text')->filter()->all());
    }

    #[Test]
    public function a_fruit_count_and_a_health_case_can_name_the_stems(): void
    {
        $mat = $this->banana();
        $this->actingAs($this->owner)->postJson($this->url("plants/{$mat}/stems"), [])->assertCreated();
        $daughter = $this->stemId($mat, 2);
        $other = $this->stemId($this->banana(44.21), 1);

        // Fruit count of one stem's bunch.
        $this->subscription ??= $this->subscribe($this->farm);
        $this->subscription->addons()->attach(Addon::query()->where('code', 'fruit_tracking')->value('id'), ['id' => (string) Str::uuid7()]);
        app(Entitlements::class)->flush();
        $count = ['stage' => 'young', 'counted_on' => now()->toDateString(), 'count' => 150];
        $this->postJson($this->url("plants/{$mat}/fruit-counts"), [...$count, 'plant_stem_id' => $other])->assertUnprocessable()->assertJsonValidationErrors('plant_stem_id');
        $this->postJson($this->url("plants/{$mat}/fruit-counts"), [...$count, 'plant_stem_id' => $daughter])->assertCreated();
        $this->assertSame($daughter, FruitCount::query()->withoutGlobalScopes()->value('plant_stem_id'));
        $fruit = $this->get($this->url("plants/{$mat}"))->viewData('page')['props']['fruit'];
        $this->assertCount(2, $fruit['stems']);
        $this->assertNotNull($fruit['counts'][0]['stem']);

        // A health case on the mat, naming the affected stem.
        $this->assertCount(2, $this->get($this->url('cases/new').'?plant_ids[]='.$mat)->assertOk()->viewData('page')['props']['stems']);
        $this->post($this->url('cases'), ['target' => 'plants', 'plant_ids' => [$mat], 'stem_ids' => [$other], 'severity' => 'moderate', 'description' => 'ذبول'])
            ->assertSessionHasErrors('stem_ids');
        $this->post($this->url('cases'), ['target' => 'plants', 'plant_ids' => [$mat], 'stem_ids' => [$daughter], 'severity' => 'moderate', 'description' => 'ذبول'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $case = HealthCase::query()->withoutGlobalScopes()->latest('number')->firstOrFail();
        $this->assertSame([$daughter], $case->stems()->pluck('plant_stems.id')->all());
        $shown = $this->get($this->url("cases/{$case->id}"))->assertOk()->viewData('page')['props']['case']['stems'];
        $this->assertCount(1, $shown);
    }

    private ?Subscription $subscription = null;

    #[Test]
    public function grid_placed_and_recropped_bananas_get_a_mother_and_older_bananas_get_one_on_first_view(): void
    {
        $this->actingAs($this->owner);
        // A mango changed to banana in bulk.
        $mango = $this->postJson($this->url('plants'), ['longitude' => 44.3, 'latitude' => 15.3, 'crop_id' => $this->crop('mango')->id])->json('plant.id');
        $this->postJson($this->url('plants/bulk'), ['ids' => [$mango], 'action' => 'crop', 'crop_id' => $this->crop('banana')->id])->assertOk();
        $this->assertCount(1, $this->standing($mango));

        // A banana stored without going through the map (older data) gets its mother on first view.
        tenancy()->initialize($this->organization);
        $old = Plant::query()->create(['farm_id' => $this->farm->id, 'crop_id' => $this->crop('banana')->id]);
        tenancy()->end();
        $this->assertCount(0, $this->standing($old->id));
        $this->get($this->url("plants/{$old->id}"))->assertOk();
        $this->assertSame(StemRole::Mother, $this->standing($old->id)->first()->role);
    }

    #[Test]
    public function stems_of_another_farm_cannot_be_reached(): void
    {
        $mat = $this->banana();
        $stem = $this->stemId($mat, 1);
        $otherFarm = $this->farmFor($this->organization);

        $this->actingAs($this->owner)->patchJson("/farms/{$otherFarm->id}/stems/{$stem}", ['stage' => 'ready'])->assertNotFound();
        $this->postJson("/farms/{$otherFarm->id}/plants/{$mat}/stems", [])->assertNotFound();

        // Another organization's owner cannot see the stem at all.
        $stranger = $this->memberOf(Organization::factory()->create(), Role::OrgOwner);
        $this->actingAs($stranger)->patchJson($this->url("stems/{$stem}"), ['stage' => 'ready'])->assertForbidden();
        $this->assertSame(StemStage::Growing, PlantStem::query()->withoutGlobalScopes()->findOrFail($stem)->stage);
    }

    #[Test]
    public function an_organization_sets_the_stems_kept_per_mat_on_its_crop(): void
    {
        tenancy()->initialize($this->organization);
        Crop::query()->create([
            'base_id' => $this->crop('banana')->id, 'code' => 'banana', 'name_translations' => ['ar' => 'موز', 'en' => 'Banana'],
            'category' => 'fruit', 'lifecycle' => 'perennial', 'harvest_part' => 'fruit', 'max_stems' => 3,
        ]);
        tenancy()->end();
        app(CropCatalogue::class)->flush();

        $mat = $this->banana();
        $this->actingAs($this->owner)->postJson($this->url("plants/{$mat}/stems"), [])->assertCreated();
        $this->postJson($this->url("plants/{$mat}/stems"), [])->assertCreated();
        $this->postJson($this->url("plants/{$mat}/stems"), [])->assertUnprocessable()->assertJsonValidationErrors('stem');
    }

    #[Test]
    public function plants_already_on_the_map_get_a_stem_when_their_crop_starts_to_grow_in_mats(): void
    {
        $mango = $this->crop('mango');
        $plant = $this->actingAs($this->owner)->postJson($this->url('plants'), ['longitude' => 44.3, 'latitude' => 15.3, 'crop_id' => $mango->id])->json('plant.id');
        $other = $this->farmFor(Organization::factory()->create());
        $elsewhere = Plant::query()->create(['organization_id' => $other->organization_id, 'farm_id' => $other->id, 'crop_id' => $mango->id]);

        // An organization's own copy changes only its own plants.
        $copy = $mango->customizeFor($this->organization->id);
        $copy->update(['max_stems' => 3]);
        $this->assertSame(StemRole::Mother, $this->standing($plant)->sole()->role);
        $this->assertCount(0, $this->standing($elsewhere->id));
        $this->assertSame(1, $this->getJson($this->url("plants/{$plant}/panel"))->json('plant.stems.standing'));

        // The platform's change reaches the others, and never adds a second stem.
        $mango->update(['max_stems' => 2]);
        $this->assertCount(1, $this->standing($elsewhere->id));
        $this->assertCount(1, $this->standing($plant));
    }
}

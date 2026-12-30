<?php

namespace Tests\Feature\Farms;

use App\Domains\Access\Enums\Role;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\GrowthStage;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Models\PlantNote;
use App\Domains\Farms\Models\PlantNotePhoto;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PlantHistoryTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $owner;

    private User $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create(['default_locale' => 'ar']);
        $this->farm = $this->farmFor($this->organization);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner, ['name' => 'Owner']);
        $this->worker = $this->memberOf($this->organization, Role::Supervisor, ['name' => 'Worker']);
        $this->farm->users()->attach($this->worker->id, ['id' => (string) Str::uuid7()]);
        Storage::fake(config('filesystems.default'));
    }

    private function crop(string $code): Crop
    {
        return Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->firstOrFail();
    }

    private function plant(array $attributes = []): string
    {
        return $this->actingAs($this->owner)->postJson("/farms/{$this->farm->id}/plants", [
            'longitude' => 44.2, 'latitude' => 15.35, 'crop_id' => $this->crop('mango')->id, ...$attributes,
        ])->assertCreated()->json('plant.id');
    }

    /** @return list<array<string, mixed>> */
    private function timeline(string $plant, ?User $user = null): array
    {
        return $this->actingAs($user ?? $this->owner)->getJson("/farms/{$this->farm->id}/plants/{$plant}/timeline")->assertOk()->json('timeline');
    }

    /** A photo added while notes still took photos. */
    private function oldPhoto(PlantNote $note): PlantNotePhoto
    {
        $disk = (string) config('filesystems.default');
        $path = (string) UploadedFile::fake()->image('leaf.jpg')->store("plant-photos/{$note->plant_id}", $disk);

        return $note->photos()->create(['disk' => $disk, 'path' => $path, 'mime' => 'image/jpeg', 'size' => 1000]);
    }

    #[Test]
    public function the_history_collects_changes_stages_harvests_and_notes(): void
    {
        $plant = $this->plant(['planted_at' => now()->subYear()->toDateString()]);
        $other = $this->plant(['longitude' => 44.2001]);

        $this->patchJson("/farms/{$this->farm->id}/plants/{$plant}", ['health_score' => 3, 'height_cm' => 180])->assertOk();
        $this->postJson("/farms/{$this->farm->id}/plants/bulk", ['ids' => [$plant, $other], 'action' => 'status', 'status' => 'under_treatment'])->assertOk();
        $stage = GrowthStage::query()->where('crop_id', $this->crop('mango')->id)->where('bbch_code', '6')->firstOrFail();
        $this->actingAs($this->worker)->postJson("/farms/{$this->farm->id}/stage-observations", [
            'plant_ids' => [$plant, $other], 'growth_stage_id' => $stage->id, 'observed_on' => now()->toDateString(),
        ])->assertCreated();
        tenancy()->initialize($this->organization);
        $store = Warehouse::query()->create(['name' => 'Store', 'farm_id' => $this->farm->id]);
        tenancy()->end();
        $this->actingAs($this->worker)->postJson("/farms/{$this->farm->id}/harvests", [
            'harvested_on' => now()->toDateString(), 'plant_ids' => [$plant], 'lots' => [['quantity' => 40, 'unit' => 'kg', 'warehouse_id' => $store->id]],
        ])->assertCreated();
        $this->actingAs($this->worker)->post("/farms/{$this->farm->id}/plants/{$plant}/notes", [
            'observed_on' => now()->toDateString(), 'body' => 'أوراق صفراء في الجهة الشمالية',
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->oldPhoto(PlantNote::query()->withoutGlobalScopes()->firstOrFail());

        $entries = collect($this->timeline($plant));
        $this->assertEqualsCanonicalizing(['added', 'changed', 'stage', 'harvest', 'note'], $entries->pluck('type')->unique()->values()->all());

        $own = $entries->first(fn ($e) => $e['type'] === 'changed' && collect($e['changes'])->contains('field', 'health_score'));
        $this->assertSame('Owner', $own['by']);
        $this->assertSame(['field' => 'height_cm', 'from' => null, 'to' => '180'], collect($own['changes'])->firstWhere('field', 'height_cm'));
        $bulk = $entries->first(fn ($e) => $e['type'] === 'changed' && ($e['with_others'] ?? 0) === 1);
        $this->assertSame('status', $bulk['changes'][0]['field']);
        $this->assertSame(1, $entries->firstWhere('type', 'stage')['with_others']);
        $this->assertEquals(40, $entries->firstWhere('type', 'harvest')['lots'][0]['quantity']);
        $note = $entries->firstWhere('type', 'note');
        $this->assertSame('Worker', $note['by']);
        $this->assertCount(1, $note['photos']);
        $this->assertTrue($note['can_delete']);

        // The other plant shares the bulk change and the stage, not this plant's note or harvest.
        $theirs = collect($this->timeline($other))->pluck('type');
        $this->assertNotContains('note', $theirs);
        $this->assertNotContains('harvest', $theirs);
        $this->assertContains('stage', $theirs);

        // Photos are private: served to people who can see the farm, nobody else.
        $this->actingAs($this->worker)->get($note['photos'][0]['url'])->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $outsider = $this->memberOf(Organization::factory()->create(), Role::OrgOwner);
        $this->actingAs($outsider)->get($note['photos'][0]['url'])->assertForbidden();
    }

    #[Test]
    public function a_whole_area_harvest_shows_on_its_plants(): void
    {
        $this->actingAs($this->owner);
        $unit = $this->postJson("/farms/{$this->farm->id}/land-units", [
            'type' => 'block', 'name' => 'Block A',
            'geometry' => ['type' => 'Polygon', 'coordinates' => [[[44.199, 15.349], [44.201, 15.349], [44.201, 15.351], [44.199, 15.351], [44.199, 15.349]]]],
        ])->assertCreated()->json('land_unit.id');
        $plant = $this->plant();
        $this->assertSame($unit, Plant::query()->withoutGlobalScopes()->find($plant)->land_unit_id);
        tenancy()->initialize($this->organization);
        $store = Warehouse::query()->create(['name' => 'Store', 'farm_id' => $this->farm->id]);
        tenancy()->end();
        $this->postJson("/farms/{$this->farm->id}/harvests", [
            'harvested_on' => now()->toDateString(), 'land_unit_id' => $unit, 'crop_id' => $this->crop('mango')->id,
            'lots' => [['quantity' => 500, 'unit' => 'kg', 'warehouse_id' => $store->id]],
        ])->assertCreated();

        $harvest = collect($this->timeline($plant))->firstWhere('type', 'harvest');
        $this->assertSame('Block A', $harvest['area']);
    }

    #[Test]
    public function notes_need_text_and_only_authors_or_managers_delete_them(): void
    {
        $plant = $this->plant();
        $url = "/farms/{$this->farm->id}/plants/{$plant}/notes";
        $this->actingAs($this->worker)->postJson($url, ['observed_on' => now()->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->actingAs($this->worker)->postJson($url, ['observed_on' => $this->farm->today()->addDay()->toDateString(), 'body' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors('observed_on');

        $this->actingAs($this->worker)->post($url, [
            'observed_on' => now()->toDateString(), 'body' => 'Pruned', 'photos' => [UploadedFile::fake()->image('a.png')],
        ], ['Accept' => 'application/json'])->assertCreated();
        $note = PlantNote::query()->withoutGlobalScopes()->firstOrFail();
        $this->assertSame(0, PlantNotePhoto::query()->count(), 'notes no longer take photos');
        $photo = $this->oldPhoto($note);
        Storage::disk($photo->disk)->assertExists($photo->path);

        $viewer = $this->memberOf($this->organization, Role::Viewer);
        $this->actingAs($viewer)->postJson($url, ['observed_on' => now()->toDateString(), 'body' => 'x'])->assertForbidden();
        $otherWorker = $this->memberOf($this->organization, Role::Supervisor);
        $this->farm->users()->attach($otherWorker->id, ['id' => (string) Str::uuid7()]);
        $this->actingAs($otherWorker)->deleteJson("{$url}/{$note->id}")->assertForbidden();
        $this->assertFalse(collect($this->timeline($plant, $otherWorker))->firstWhere('type', 'note')['can_delete']);

        $this->actingAs($this->owner)->deleteJson("{$url}/{$note->id}")->assertOk();
        $this->assertSoftDeleted($note);
        Storage::disk($photo->disk)->assertMissing($photo->path);
        $this->assertNull(collect($this->timeline($plant))->firstWhere('type', 'note'));
    }

    #[Test]
    public function a_note_is_only_deleted_through_its_own_farm(): void
    {
        $plant = $this->plant();
        $this->actingAs($this->worker)->postJson("/farms/{$this->farm->id}/plants/{$plant}/notes", [
            'observed_on' => now()->toDateString(), 'body' => 'Pruned',
        ])->assertCreated();
        $note = PlantNote::query()->withoutGlobalScopes()->firstOrFail();
        $otherFarm = $this->farmFor($this->organization);

        $this->actingAs($this->owner)->deleteJson("/farms/{$otherFarm->id}/plants/{$plant}/notes/{$note->id}")->assertNotFound();
        $this->assertNotSoftDeleted($note);
    }

    #[Test]
    public function the_plant_card_shows_the_history(): void
    {
        $plant = $this->plant();
        $this->actingAs($this->worker)->get("/farms/{$this->farm->id}/plants/{$plant}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Plants/Show')
                ->where('can.note', true)
                ->has('timeline', 1)
                ->where('timeline.0.type', 'added'));
    }
}

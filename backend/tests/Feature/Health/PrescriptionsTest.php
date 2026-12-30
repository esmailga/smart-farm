<?php

namespace Tests\Feature\Health;

use App\Domains\Access\Enums\Role;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Health\Enums\ApplicationStatus;
use App\Domains\Health\Enums\CaseOutcome;
use App\Domains\Health\Enums\CaseStatus;
use App\Domains\Health\Enums\DiagnosisConfidence;
use App\Domains\Health\Enums\PrescriptionStatus;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\HealthCondition;
use App\Domains\Health\Models\Prescription;
use App\Domains\Health\Models\SprayRestriction;
use App\Domains\Health\Models\Treatment;
use App\Domains\Health\Services\HealthCases;
use App\Domains\Health\Services\Prescriptions;
use App\Domains\Inventory\Enums\ItemType;
use App\Domains\Inventory\Enums\MovementType;
use App\Domains\Inventory\Models\Harvest;
use App\Domains\Inventory\Models\InventoryBalance;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\InventoryLedger;
use App\Domains\Tasks\Enums\TaskKind;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use App\Filament\Org\Resources\HealthCaseResource\RelationManagers\PrescriptionsRelationManager;
use App\Filament\Org\Resources\PrescriptionResource\Pages\EditPrescription;
use App\Filament\Org\Resources\PrescriptionResource\Pages\ViewPrescription;
use App\Http\Controllers\Farms\TaskController;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PrescriptionsTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $owner;

    private User $doctor;

    private User $worker;

    private LandUnit $block;

    private InventoryItem $fungicide;

    private Warehouse $store;

    /** @var list<string> */
    private array $plants;

    private HealthCase $case;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create(['default_locale' => 'en']);
        $this->farm = $this->farmFor($this->organization);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner, ['name' => 'Owner']);
        $this->doctor = $this->memberOf($this->organization, Role::AgriDoctor, ['name' => 'Dr Salem']);
        $this->worker = $this->memberOf($this->organization, Role::Supervisor, ['name' => 'Worker']);
        foreach ([$this->doctor, $this->worker] as $user) {
            $this->farm->users()->attach($user->id, ['id' => (string) Str::uuid7()]);
        }
        $this->subscribe($this->farm, 'basic', ['agri_doctor']);

        tenancy()->initialize($this->organization);
        $field = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'field', 'name' => 'North field']);
        $this->block = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'Block A', 'parent_id' => $field->id]);
        LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'Block B', 'parent_id' => $field->id]);
        $this->fungicide = InventoryItem::query()->create([
            'type' => ItemType::Pesticide, 'name' => 'Copper 50 WP', 'active_ingredient' => 'Copper oxychloride',
            'dimension' => 'mass', 'default_unit' => 'kg', 'phi_days' => 14, 'rei_hours' => 24,
        ]);
        $this->store = Warehouse::query()->create(['name' => 'Store', 'farm_id' => $this->farm->id]);
        app(InventoryLedger::class)->record($this->store, $this->fungicide, MovementType::Purchase, ['quantity' => 10, 'unit' => 'kg', 'total_cost' => 100]);
        tenancy()->end();

        $this->plants = [$this->plant(44.2), $this->plant(44.2001), $this->plant(44.2002)];
        Plant::query()->withoutGlobalScopes()->whereIn('id', $this->plants)->update(['land_unit_id' => $this->block->id]);

        $this->case = app(HealthCases::class)->open($this->farm, $this->worker, [
            'target' => 'plants', 'plant_ids' => array_slice($this->plants, 0, 2), 'severity' => 'severe', 'description' => 'Black spots',
        ]);
        $condition = HealthCondition::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', 'anthracnose')->value('id');
        tenancy()->initialize($this->organization);
        app(HealthCases::class)->diagnose($this->case, $this->doctor, $condition, DiagnosisConfidence::High, confirmed: true);
        tenancy()->end();
    }

    private function plant(float $longitude): string
    {
        $crop = Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', 'mango')->value('id');

        return $this->actingAs($this->owner)->postJson("/farms/{$this->farm->id}/plants", ['longitude' => $longitude, 'latitude' => 15.35, 'crop_id' => $crop])
            ->assertCreated()->json('plant.id');
    }

    private function enterPanel(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('org'));
        Filament::setTenant($this->organization);
        tenancy()->initialize($this->organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);
    }

    /** A signed prescription: 2 applications a week apart of the copper fungicide. */
    private function signed(array $assignees = []): Prescription
    {
        tenancy()->initialize($this->organization);
        $service = app(Prescriptions::class);
        $draft = $service->draft($this->case, $this->doctor);
        $draft->update(['applications' => 2, 'interval_days' => 7, 'starts_on' => now()->toDateString()]);
        $draft->lines()->create(['item_id' => $this->fungicide->id, 'name' => $this->fungicide->name, 'dose' => 3, 'dose_unit' => 'g_per_l', 'method' => 'spray']);
        $service->sign($draft, $this->doctor, $assignees);
        tenancy()->end();

        return $draft->refresh();
    }

    private function balance(): float
    {
        return (float) InventoryBalance::query()->withoutGlobalScopes()->where('item_id', $this->fungicide->id)->value('quantity_base');
    }

    #[Test]
    public function the_doctor_writes_a_draft_from_the_knowledge_base_and_signs_it(): void
    {
        $this->enterPanel($this->doctor);
        Livewire::test(PrescriptionsRelationManager::class, ['ownerRecord' => $this->case, 'pageClass' => ViewHealthCase::class])
            ->callTableAction('prescribe');
        $draft = Prescription::query()->where('health_case_id', $this->case->id)->firstOrFail();
        $this->assertSame(PrescriptionStatus::Draft, $draft->status);
        $this->assertNotNull($draft->diagnosis_id, 'the confirmed diagnosis is preselected');

        $edit = Livewire::test(EditPrescription::class, ['record' => $draft->id]);
        $treatment = $edit->instance()->getAction('from_knowledge_base');
        $this->assertNotNull($treatment);
        $copper = Treatment::query()->whereHas('lines', fn ($q) => $q->where('active_ingredient', 'ilike', '%copper%'))
            ->whereIn('health_condition_id', HealthCondition::query()->withoutGlobalScopes()->where('code', 'anthracnose')->pluck('id'))->firstOrFail();
        $edit->callAction('from_knowledge_base', ['treatment_id' => $copper->id])->assertHasNoActionErrors();
        $line = $draft->lines()->where('active_ingredient', 'ilike', '%copper%')->firstOrFail();
        $this->assertSame($this->fungicide->id, $line->item_id, 'a product in stock with the ingredient is picked');

        Livewire::test(ViewPrescription::class, ['record' => $draft->id])
            ->callAction('sign', ['assignees' => [$this->worker->id]])->assertHasNoActionErrors();
        $draft->refresh();
        $this->assertSame(PrescriptionStatus::Signed, $draft->status);
        $this->assertSame('Dr Salem', $draft->signed_name);
        $this->assertSame(14, $draft->lines()->where('item_id', $this->fungicide->id)->value('phi_days'), 'the label PHI applies');

        $tasks = Task::query()->where('health_case_id', $this->case->id)->where('kind', TaskKind::Treatment)->orderBy('due_on')->get();
        $this->assertCount($draft->applications, $tasks);
        $this->assertSame([$this->worker->id], $tasks->first()->assignees()->pluck('user_id')->all());
        $followUp = Task::query()->where('health_case_id', $this->case->id)->where('kind', TaskKind::FollowUp)->firstOrFail();
        $this->assertSame([$this->doctor->id], $followUp->assignees()->pluck('user_id')->all());
        $this->assertSame(CaseStatus::Treating, $this->case->refresh()->status);
        $this->assertSame('under_treatment', Plant::query()->withoutGlobalScopes()->find($this->plants[0])->status->value);
        $this->assertSame('healthy', Plant::query()->withoutGlobalScopes()->find($this->plants[2])->status->value, 'plants outside the case stay as they were');
    }

    #[Test]
    public function the_worker_records_each_application_from_the_task_and_stock_goes_down(): void
    {
        $prescription = $this->signed([$this->worker->id]);
        [$first, $second] = $prescription->applicationRuns()->get()->all();

        $this->actingAs($this->worker)->postJson("/farms/{$this->farm->id}/tasks/{$first->task_id}/complete")->assertUnprocessable();

        $this->actingAs($this->worker)->get(route('farms.treatments.show', [$this->farm, $first->id]))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Treatments/Apply')->where('can_record', true)->has('lines', 1)
                ->where('prescription.phi_days', 14));

        $this->actingAs($this->worker)->post(route('farms.treatments.store', [$this->farm, $first->id]), [
            'applied_on' => now()->toDateString(), 'warehouse_id' => $this->store->id,
            'items' => [$prescription->lines()->value('id') => ['quantity' => 500, 'unit' => 'g']],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(ApplicationStatus::Done, $first->refresh()->status);
        $this->assertEqualsWithDelta(9.5, $this->balance(), 0.0001);

        // The prescription page lists who recorded each application.
        $this->enterPanel($this->doctor);
        Livewire::test(ViewPrescription::class, ['record' => $prescription->id])->assertOk()->assertSee($this->worker->name);
        $this->assertSame(TaskStatus::Done, Task::query()->withoutGlobalScopes()->find($first->task_id)->status);
        $restriction = SprayRestriction::query()->withoutGlobalScopes()->firstOrFail();
        $this->assertSame(now()->addDays(14)->toDateString(), $restriction->harvest_allowed_on->toDateString());
        $this->assertSame(PrescriptionStatus::Signed, $prescription->refresh()->status);

        $this->actingAs($this->worker)->post(route('farms.treatments.store', [$this->farm, $second->id]), [
            'applied_on' => now()->toDateString(), 'warehouse_id' => $this->store->id,
            'items' => [$prescription->lines()->value('id') => ['quantity' => '']],
        ])->assertSessionHasErrors();
        $this->actingAs($this->worker)->post(route('farms.treatments.store', [$this->farm, $second->id]), [
            'applied_on' => now()->toDateString(), 'warehouse_id' => $this->store->id,
            'items' => [$prescription->lines()->value('id') => ['quantity' => 0.5, 'unit' => 'kg']],
        ])->assertSessionHasNoErrors();

        $this->assertSame(PrescriptionStatus::Completed, $prescription->refresh()->status);
        $this->assertSame(CaseStatus::Monitoring, $this->case->refresh()->status);
        $followUp = Task::query()->withoutGlobalScopes()->where('health_case_id', $this->case->id)->where('kind', TaskKind::FollowUp)->firstOrFail();
        $this->assertSame(now()->addDays(7)->toDateString(), $followUp->due_on->toDateString(), 'follow-up 7 days after the last application');
    }

    #[Test]
    public function a_treatment_cannot_be_dated_before_the_prescription_was_signed(): void
    {
        $prescription = $this->signed([$this->worker->id]);
        $first = $prescription->applicationRuns()->firstOrFail();
        $apply = fn (string $day) => $this->actingAs($this->worker)->post(route('farms.treatments.store', [$this->farm, $first->id]), [
            'applied_on' => $day, 'warehouse_id' => $this->store->id,
            'items' => [$prescription->lines()->value('id') => ['quantity' => 500, 'unit' => 'g']],
        ]);
        $this->travel(3)->days();

        $this->actingAs($this->worker)->get(route('farms.treatments.show', [$this->farm, $first->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('prescription.signed_on', $prescription->signedOn($this->farm)));
        $apply($this->farm->today()->subDays(4)->toDateString())->assertSessionHasErrors('applied_on');
        $this->assertSame(ApplicationStatus::Pending, $first->refresh()->status);
        $this->assertSame(0, SprayRestriction::query()->withoutGlobalScopes()->count());

        $apply($this->farm->today()->subDays(3)->toDateString())->assertSessionHasNoErrors();
        $this->assertSame(ApplicationStatus::Done, $first->refresh()->status);
    }

    #[Test]
    public function the_days_to_wait_before_harvest_count_from_the_day_on_the_farm(): void
    {
        // 1:30 AM in Yemen is still the day before on the server's clock.
        $this->travelTo($this->farm->today()->addDays(2)->subHours(3)->addMinutes(90));
        $today = $this->farm->today();
        $this->assertNotSame(now()->toDateString(), $today->toDateString());
        $prescription = $this->signed([$this->worker->id]);

        $this->actingAs($this->worker)->post(route('farms.treatments.store', [$this->farm, $prescription->applicationRuns()->firstOrFail()->id]), [
            'applied_on' => $today->toDateString(), 'warehouse_id' => $this->store->id,
            'items' => [$prescription->lines()->value('id') => ['quantity' => 500, 'unit' => 'g']],
        ])->assertSessionHasNoErrors();

        $restriction = SprayRestriction::query()->withoutGlobalScopes()->firstOrFail();
        $this->assertSame($today->addDays(14)->toDateString(), $restriction->harvest_allowed_on->toDateString());
        $this->assertSame(now()->addHours(24)->format('Y-m-d H:i'), $restriction->entry_allowed_at->format('Y-m-d H:i'));
    }

    /** @return array{case: string, plant: string, follow_up: string} */
    private function state(): array
    {
        return [
            'case' => $this->case->refresh()->status->value,
            'plant' => Plant::query()->withoutGlobalScopes()->findOrFail($this->plants[0])->status->value,
            'follow_up' => Task::query()->withoutGlobalScopes()->where('health_case_id', $this->case->id)->where('kind', TaskKind::FollowUp)->sole()->status->value,
        ];
    }

    #[Test]
    public function cancelling_before_anything_was_applied_puts_everything_back(): void
    {
        $prescription = $this->signed([$this->worker->id]);
        $this->assertSame(['case' => 'treating', 'plant' => 'under_treatment', 'follow_up' => 'open'], $this->state());
        $seen = (int) DB::selectOne("SELECT nextval('sync_version_seq') AS v")->v;

        app(Prescriptions::class)->cancel($prescription);
        $this->assertSame(['case' => 'diagnosing', 'plant' => 'healthy', 'follow_up' => 'cancelled'], $this->state());
        $this->assertSame(0, Task::query()->withoutGlobalScopes()->where('health_case_id', $this->case->id)->where('status', TaskStatus::Open)->count());

        // A device that last looked before the cancellation hears about every change.
        $this->assertSame(3, Task::query()->withoutGlobalScopes()->where('health_case_id', $this->case->id)->where('sync_version', '>', $seen)->count());
        $this->assertSame(2, Plant::query()->withoutGlobalScopes()->where('sync_version', '>', $seen)->count());

        // Signing a new one opens the follow-up again.
        $this->signed([$this->worker->id]);
        $this->assertSame(['case' => 'treating', 'plant' => 'under_treatment', 'follow_up' => 'open'], $this->state());
    }

    #[Test]
    public function cancelling_after_an_application_keeps_the_follow_up(): void
    {
        $prescription = $this->signed([$this->worker->id]);
        $this->actingAs($this->worker)->post(route('farms.treatments.store', [$this->farm, $prescription->applicationRuns()->firstOrFail()->id]), [
            'applied_on' => $this->farm->today()->toDateString(), 'warehouse_id' => $this->store->id,
            'items' => [$prescription->lines()->value('id') => ['quantity' => 500, 'unit' => 'g']],
        ])->assertSessionHasNoErrors();

        app(Prescriptions::class)->cancel($prescription->refresh());
        $this->assertSame(['case' => 'treating', 'plant' => 'under_treatment', 'follow_up' => 'open'], $this->state());
        $this->assertSame([ApplicationStatus::Done, ApplicationStatus::Cancelled], $prescription->applicationRuns()->get()->pluck('status')->all());
    }

    #[Test]
    public function cancelling_a_draft_leaves_the_signed_prescription_alone(): void
    {
        $signed = $this->signed([$this->worker->id]);
        tenancy()->initialize($this->organization);
        $draft = app(Prescriptions::class)->newVersion($signed, $this->doctor);
        app(Prescriptions::class)->cancel($draft);
        tenancy()->end();
        $this->assertSame(PrescriptionStatus::Signed, $signed->refresh()->status);
        $this->assertSame(['case' => 'treating', 'plant' => 'under_treatment', 'follow_up' => 'open'], $this->state());
    }

    #[Test]
    public function harvest_is_blocked_during_the_pre_harvest_interval_unless_the_owner_gives_a_reason(): void
    {
        $prescription = $this->signed();
        $first = $prescription->applicationRuns()->firstOrFail();
        $this->actingAs($this->owner)->post(route('farms.treatments.store', [$this->farm, $first->id]), [
            'applied_on' => now()->toDateString(), 'warehouse_id' => $this->store->id,
            'items' => [$prescription->lines()->value('id') => ['quantity' => 1, 'unit' => 'kg']],
        ])->assertSessionHasNoErrors();

        $harvest = fn (User $user, array $source, array $extra = []) => $this->actingAs($user)->postJson("/farms/{$this->farm->id}/harvests", [
            'harvested_on' => now()->toDateString(), ...$source, ...$extra,
            'lots' => [['quantity' => 20, 'unit' => 'kg', 'warehouse_id' => $this->store->id]],
        ]);

        $harvest($this->worker, ['plant_ids' => [$this->plants[0]]])->assertUnprocessable()->assertJsonValidationErrors('phi');
        $harvest($this->worker, ['land_unit_id' => $this->block->id])->assertUnprocessable()->assertJsonValidationErrors('phi');
        $harvest($this->worker, ['plant_ids' => [$this->plants[0]]], ['phi_override_reason' => 'Buyer waiting'])->assertUnprocessable();
        $harvest($this->worker, ['plant_ids' => [$this->plants[2]]])->assertCreated();

        $harvest($this->owner, ['plant_ids' => [$this->plants[1]]], ['phi_override_reason' => 'Export contract, lab residue test passed'])->assertCreated();
        $logged = Harvest::query()->withoutGlobalScopes()->whereNotNull('phi_override_reason')->firstOrFail();
        $this->assertSame($this->owner->id, $logged->phi_override_by);

        $this->travel(15)->days();
        $harvest($this->worker, ['plant_ids' => [$this->plants[0]]])->assertCreated();
    }

    #[Test]
    public function a_fertilizer_with_a_pre_harvest_interval_blocks_its_section(): void
    {
        tenancy()->initialize($this->organization);
        $mix = InventoryItem::query()->create(['type' => ItemType::Fertilizer, 'name' => 'NPK + insecticide', 'dimension' => 'mass', 'default_unit' => 'kg', 'phi_days' => 7]);
        app(InventoryLedger::class)->record($this->store, $mix, MovementType::Purchase, ['quantity' => 10, 'unit' => 'kg', 'total_cost' => 10]);
        tenancy()->end();

        $this->actingAs($this->worker)->postJson("/farms/{$this->farm->id}/fertilizer-applications", [
            'item_id' => $mix->id, 'method' => 'soil', 'warehouse_id' => $this->store->id, 'applied_on' => now()->toDateString(),
            'areas' => [['land_unit_id' => $this->block->id, 'quantity' => 2, 'unit' => 'kg']],
        ])->assertCreated();

        $this->actingAs($this->worker)->postJson("/farms/{$this->farm->id}/harvests", [
            'harvested_on' => now()->toDateString(), 'plant_ids' => [$this->plants[2]],
            'lots' => [['quantity' => 5, 'unit' => 'kg', 'warehouse_id' => $this->store->id]],
        ])->assertUnprocessable()->assertJsonValidationErrors('phi');
    }

    #[Test]
    public function the_re_entry_interval_shows_on_the_plant_card_and_tasks(): void
    {
        $prescription = $this->signed([$this->worker->id]);
        $first = $prescription->applicationRuns()->firstOrFail();
        $this->actingAs($this->worker)->post(route('farms.treatments.store', [$this->farm, $first->id]), [
            'applied_on' => now()->toDateString(), 'warehouse_id' => $this->store->id,
            'items' => [$prescription->lines()->value('id') => ['quantity' => 1, 'unit' => 'kg']],
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->worker)->getJson("/farms/{$this->farm->id}/plants/{$this->plants[0]}/panel")->assertOk()
            ->assertJsonPath('plant.safety.no_entry', fn ($text) => str_contains((string) $text, 'Copper 50 WP'))
            ->assertJsonPath('plant.safety.no_harvest', fn ($text) => str_contains((string) $text, 'Copper 50 WP'));
        $this->actingAs($this->worker)->getJson("/farms/{$this->farm->id}/plants/{$this->plants[2]}/panel")
            ->assertJsonPath('plant.safety.no_entry', null);

        tenancy()->initialize($this->organization);
        Task::query()->create(['farm_id' => $this->farm->id, 'land_unit_id' => $this->block->id, 'title' => 'Prune']);
        $tasks = collect(TaskController::forMap($this->farm, $this->owner));
        tenancy()->end();
        $this->assertNotNull($tasks->firstWhere('title', 'Prune')['no_entry']);
        $this->assertNotNull($tasks->firstWhere('kind', 'treatment')['action_url']);

        $this->travel(25)->hours();
        $this->actingAs($this->worker)->getJson("/farms/{$this->farm->id}/plants/{$this->plants[0]}/panel")
            ->assertJsonPath('plant.safety.no_entry', null);
    }

    #[Test]
    public function a_new_version_replaces_the_signed_one_and_closing_the_case_stops_treatment(): void
    {
        $v1 = $this->signed();
        tenancy()->initialize($this->organization);
        $service = app(Prescriptions::class);
        $v2 = $service->newVersion($v1, $this->doctor);
        $this->assertSame(2, $v2->version);
        $this->assertSame(1, $v2->lines()->count());
        $v2->update(['applications' => 1]);
        $service->sign($v2, $this->doctor);
        tenancy()->end();

        $this->assertSame(PrescriptionStatus::Superseded, $v1->refresh()->status);
        $this->assertSame(0, $v1->applicationRuns()->where('status', 'pending')->count());
        $this->assertSame(2, Task::query()->withoutGlobalScopes()->where('health_case_id', $this->case->id)->where('kind', TaskKind::Treatment)->where('status', TaskStatus::Cancelled)->count());

        tenancy()->initialize($this->organization);
        app(HealthCases::class)->close($this->case->refresh(), $this->doctor, CaseOutcome::Resolved);
        tenancy()->end();
        $this->assertSame(0, $v2->applicationRuns()->where('status', 'pending')->count());
        $this->assertSame('healthy', Plant::query()->withoutGlobalScopes()->find($this->plants[0])->status->value);
        $this->assertSame(TaskStatus::Done, Task::query()->withoutGlobalScopes()->where('health_case_id', $this->case->id)->where('kind', TaskKind::FollowUp)->value('status'));
    }

    #[Test]
    public function the_signed_prescription_downloads_as_a_pdf_in_arabic_and_english(): void
    {
        $prescription = $this->signed();
        foreach (['ar', 'en'] as $language) {
            $response = $this->actingAs($this->worker)->get(route('farms.prescriptions.pdf', [$this->farm, $prescription->id, 'language' => $language]));
            $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', $response->getContent());
        }

        tenancy()->initialize($this->organization);
        $draft = app(Prescriptions::class)->newVersion($prescription, $this->doctor);
        tenancy()->end();
        $this->actingAs($this->worker)->get(route('farms.prescriptions.pdf', [$this->farm, $draft->id]))->assertNotFound();
    }

    #[Test]
    public function only_doctors_with_the_add_on_prescribe_and_drafts_cannot_be_opened_by_others(): void
    {
        $manager = $this->memberOf($this->organization, Role::FarmManager);
        $this->enterPanel($manager);
        // Managers follow cases but do not sign prescriptions.
        $this->assertFalse(Gate::allows('prescribe', $this->case));

        $this->enterPanel($this->doctor);
        $this->assertTrue(Gate::allows('prescribe', $this->case));
        $draft = app(Prescriptions::class)->draft($this->case, $this->doctor);
        Livewire::test(EditPrescription::class, ['record' => $draft->id])->assertOk();

        $this->enterPanel($manager);
        Livewire::test(EditPrescription::class, ['record' => $draft->id])->assertForbidden();
    }
}

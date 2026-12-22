<?php

namespace Tests\Feature\Blueprints;

use App\Domains\Access\Enums\Role;
use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Models\LabTestSuggestion;
use App\Domains\Analysis\Models\MeasurementRange;
use App\Domains\Analysis\Services\AmountSuggestions;
use App\Domains\Analysis\Services\LabTests;
use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Blueprints\Models\BlueprintLink;
use App\Domains\Blueprints\Models\ClientRecord;
use App\Domains\Blueprints\Models\PlanBlueprint;
use App\Domains\Blueprints\Models\PlanBlueprintLine;
use App\Domains\Blueprints\Notifications\BlueprintChanged;
use App\Domains\Blueprints\Services\BlueprintUpdates;
use App\Domains\Blueprints\Services\Change;
use App\Domains\Blueprints\Services\ClientRecords;
use App\Domains\Blueprints\Services\PlanStarter;
use App\Domains\Calendar\Models\CropCalendar;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\GrowthStage;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Fertilization\Models\FertilizationPlanAmount;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Irrigation\Models\IrrigationPlan;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Admin\Resources\CropCalendarResource\Pages\EditCropCalendar;
use App\Filament\Admin\Resources\CropResource\Pages\EditCrop;
use App\Filament\Admin\Resources\FertilizationBlueprintResource\Pages\CreateFertilizationBlueprint;
use App\Filament\Admin\Resources\FertilizationBlueprintResource\Pages\EditFertilizationBlueprint;
use App\Filament\Org\Resources\BlueprintUpdateResource\Pages\ReviewBlueprintUpdate;
use App\Filament\Org\Resources\FertilizationPlanResource\Pages\ListFertilizationPlans;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The platform's crops, calendars and plans are blueprints: clients work on their own copy,
 * the platform sees it, and later changes are offered to the client line by line.
 */
class BlueprintsTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $admin;

    private User $owner;

    private User $engineer;

    private User $worker;

    private LandUnit $north;

    private LandUnit $south;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create(['default_locale' => 'ar']);
        $this->farm = $this->farmFor($this->organization);
        $this->admin = User::factory()->platformAdmin()->create();
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner);
        $this->engineer = $this->memberOf($this->organization, Role::AgriEngineer);
        $this->worker = $this->memberOf($this->organization, Role::Worker);
        foreach ([$this->engineer, $this->worker] as $user) {
            $this->farm->users()->attach($user->id, ['id' => (string) Str::uuid7()]);
        }
        tenancy()->initialize($this->organization);
        $this->north = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'North']);
        $this->south = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'South']);
        foreach ([[$this->north, 8, 'healthy'], [$this->north, 1, 'dead'], [$this->south, 3, 'healthy']] as [$unit, $count, $status]) {
            for ($i = 0; $i < $count; $i++) {
                Plant::query()->create(['farm_id' => $this->farm->id, 'land_unit_id' => $unit->id, 'crop_id' => $this->crop('mango')->id, 'status' => $status]);
            }
        }
        tenancy()->end();
    }

    private function crop(string $code): Crop
    {
        return Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->firstOrFail();
    }

    private function stage(string $crop, int $index = 0): GrowthStage
    {
        return GrowthStage::query()->where('crop_id', $this->crop($crop)->id)->orderBy('sort')->skip($index)->firstOrFail();
    }

    private function enterOrg(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('org'));
        Filament::setTenant($this->organization);
        tenancy()->initialize($this->organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);
    }

    private function enterAdmin(): void
    {
        tenancy()->end();
        $this->actingAs($this->admin);
        Filament::setTenant(null, isQuiet: true);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function fertilizerBlueprint(): PlanBlueprint
    {
        $blueprint = PlanBlueprint::query()->create([
            'kind' => BlueprintKind::Fertilization, 'crop_id' => $this->crop('mango')->id, 'name' => ['ar' => 'تسميد المانجو', 'en' => 'Mango feeding'],
        ]);
        $blueprint->lines()->create([
            'product' => ['ar' => 'يوريا', 'en' => 'Urea'], 'method' => 'soil', 'growth_stage_id' => $this->stage('mango')->id,
            'quantity' => 250, 'unit' => 'g', 'basis' => 'per_tree', 'timing' => ['ar' => 'بعد الري', 'en' => 'After irrigation'], 'sort' => 0,
        ]);
        $blueprint->lines()->create(['product' => ['ar' => 'سلفات البوتاسيوم', 'en' => 'Potassium sulphate'], 'method' => 'fertigation', 'quantity' => 100, 'unit' => 'g', 'basis' => 'per_tree', 'sort' => 1]);

        return $blueprint;
    }

    private function start(PlanBlueprint $blueprint): FertilizationPlan|IrrigationPlan
    {
        tenancy()->initialize($this->organization);
        $plan = app(PlanStarter::class)->start($blueprint, $this->farm);
        tenancy()->end();

        return $plan;
    }

    private function linkOf(string $subjectId): BlueprintLink
    {
        return BlueprintLink::query()->withoutGlobalScopes()->where('subject_id', $subjectId)->firstOrFail();
    }

    /** @return array<string, Change> by label */
    private function changes(BlueprintLink $link): array
    {
        return collect(app(BlueprintUpdates::class)->changes($link->refresh()))->keyBy('label')->all();
    }

    /** @param array<string, string> $choices label => take | leave */
    private function decide(BlueprintLink $link, array $choices): array
    {
        $changes = $this->changes($link);
        $decisions = [];
        foreach ($choices as $label => $decision) {
            $decisions[$changes[$label]->id] = ['token' => $changes[$label]->token, 'decision' => $decision];
        }

        return app(BlueprintUpdates::class)->decide($link, $decisions);
    }

    #[Test]
    public function the_admin_writes_a_fertilization_blueprint_and_a_client_starts_a_plan_from_it(): void
    {
        $this->enterAdmin();
        $page = Livewire::test(CreateFertilizationBlueprint::class);
        $line = array_key_first($page->get('data.lines'));
        $page->fillForm([
            'name_translations' => ['ar' => 'تسميد المانجو', 'en' => 'Mango feeding'], 'crop_id' => $this->crop('mango')->id,
            "lines.{$line}.product_translations.ar" => 'يوريا', "lines.{$line}.product_translations.en" => 'Urea',
            "lines.{$line}.method" => 'soil', "lines.{$line}.quantity" => 250, "lines.{$line}.unit" => 'g', "lines.{$line}.basis" => 'per_tree',
        ])->call('create')->assertHasNoFormErrors();
        $blueprint = PlanBlueprint::query()->sole();
        $this->assertSame(BlueprintKind::Fertilization, $blueprint->kind);
        $this->assertSame('Urea', $blueprint->lines()->sole()->getTranslation('product', 'en'));

        $this->enterOrg($this->engineer);
        $stocked = InventoryItem::query()->create(['type' => 'fertilizer', 'name' => 'UREA', 'dimension' => 'mass', 'default_unit' => 'kg']);
        Livewire::test(ListFertilizationPlans::class)
            ->callAction('start_from_blueprint', ['blueprint_id' => $blueprint->id, 'farm_id' => $this->farm->id, 'sections' => [$this->north->id, $this->south->id]])
            ->assertHasNoFormErrors();

        $plan = FertilizationPlan::query()->sole();
        $this->assertSame('تسميد المانجو', $plan->name);
        $line = $plan->lines()->with('amounts')->sole();
        $this->assertSame($stocked->id, $line->item_id);
        // 8 living trees × 250 g = 2 kg; 3 trees × 250 g = 750 g.
        $this->assertEqualsCanonicalizing(
            [[$this->north->id, 2.0, 'kg'], [$this->south->id, 750.0, 'g']],
            $line->amounts->map(fn (FertilizationPlanAmount $a) => [$a->land_unit_id, (float) $a->quantity, $a->unit])->all(),
        );
    }

    #[Test]
    public function changes_to_a_fertilization_blueprint_are_taken_or_left_line_by_line(): void
    {
        $blueprint = $this->fertilizerBlueprint();
        $plan = $this->start($blueprint);
        $link = $this->linkOf($plan->id);
        $this->assertSame([], $this->changes($link));

        // Planting more trees is not a change to the plan or the blueprint.
        tenancy()->initialize($this->organization);
        Plant::query()->create(['farm_id' => $this->farm->id, 'land_unit_id' => $this->south->id, 'crop_id' => $this->crop('mango')->id]);
        tenancy()->end();
        $this->assertSame(0, app(ClientRecords::class)->differences(ClientRecord::query()->findOrFail($plan->id)));

        [$urea, $potassium] = $blueprint->lines()->get();
        $urea->update(['quantity' => 500]);
        $potassium->delete();
        $blueprint->lines()->create(['product' => ['ar' => 'كبريت', 'en' => 'Sulphur'], 'method' => 'soil', 'quantity' => 1, 'unit' => 'kg', 'basis' => 'per_tree', 'sort' => 2]);

        app()->setLocale('en');
        $changes = $this->changes($link);
        $this->assertCount(3, $changes);
        $labels = array_keys($changes);
        $label = fn (string $start) => collect($labels)->first(fn (string $l) => str_starts_with($l, $start));
        $this->assertNull($changes[$label('Potassium')]->now);
        $this->assertNull($changes[$label('Sulphur')]->yours);

        $result = $this->decide($link, [$label('Urea') => 'take', $label('Potassium') => 'leave']);
        $this->assertSame(['taken' => 1, 'left' => 1, 'waiting' => 1], $result);

        $lines = $plan->lines()->with('amounts')->get();
        $this->assertCount(2, $lines, 'the line left alone is still in the plan and the new one is not added yet');
        $this->assertSame(4.0, (float) $lines->firstWhere('blueprint_line_id', $urea->id)->amounts->firstWhere('land_unit_id', $this->north->id)->quantity);
        $this->assertSame([$label('Sulphur')], array_keys($this->changes($link)), 'an undecided line keeps waiting');

        $this->assertSame(0, $this->decide($link, [$label('Sulphur') => 'take'])['waiting']);
        $this->assertSame(3, $plan->lines()->count());
        $this->assertSame(1, InventoryItem::query()->withoutGlobalScopes()->where('organization_id', $this->organization->id)->where('name', 'كبريت')->count());
    }

    #[Test]
    public function a_decision_made_on_an_older_version_of_the_blueprint_is_not_applied(): void
    {
        $blueprint = $this->fertilizerBlueprint();
        $plan = $this->start($blueprint);
        $link = $this->linkOf($plan->id);
        $urea = $blueprint->lines()->firstOrFail();
        $urea->update(['quantity' => 500]);
        $seen = array_values($this->changes($link))[0];
        $urea->update(['quantity' => 900]);

        $result = app(BlueprintUpdates::class)->decide($link, [$seen->id => ['token' => $seen->token, 'decision' => 'take']]);

        $this->assertSame(['taken' => 0, 'left' => 0, 'waiting' => 1], $result);
    }

    #[Test]
    public function irrigation_blueprints_keep_the_clients_water_source_and_settle_what_the_client_already_has(): void
    {
        $blueprint = PlanBlueprint::query()->create(['kind' => BlueprintKind::Irrigation, 'crop_id' => $this->crop('mango')->id, 'name' => ['ar' => 'ري', 'en' => 'Water']]);
        $first = $blueprint->lines()->create(['method' => 'drip', 'growth_stage_id' => $this->stage('mango')->id, 'every_days' => 3, 'litres_per_tree' => 40, 'sort' => 0]);
        $second = $blueprint->lines()->create(['method' => 'drip', 'growth_stage_id' => $this->stage('mango', 1)->id, 'every_days' => 5, 'litres_per_tree' => 60, 'sort' => 1]);
        $plan = $this->start($blueprint);
        $link = $this->linkOf($plan->id);
        $plan->lines()->where('blueprint_line_id', $first->id)->firstOrFail()->update(['every_days' => 2]);

        $first->update(['every_days' => 2]);
        $this->assertSame([], $this->changes($link), 'the client already waters every 2 days');

        $second->update(['litres_per_tree' => 75]);
        $this->assertCount(1, $this->changes($link));
        $this->decide($link, [array_key_first($this->changes($link)) => 'take']);
        $this->assertSame(75.0, (float) $plan->lines()->where('blueprint_line_id', $second->id)->value('litres_per_tree'));
    }

    #[Test]
    public function saving_a_crop_notifies_the_clients_that_customised_it_and_only_those_who_can_edit_it(): void
    {
        Notification::fake();
        $crop = $this->crop('banana');
        $copy = $crop->customizeFor($this->organization->id);
        $copy->update(['name_translations' => ['ar' => 'موزنا', 'en' => 'Our banana']]);
        $other = Organization::factory()->create();
        $otherOwner = $this->memberOf($other, Role::OrgOwner);

        $this->enterAdmin();
        Livewire::test(EditCrop::class, ['record' => $crop->id])->fillForm(['scientific_name' => 'Musa', 'max_stems' => 2])->call('save')->assertHasNoFormErrors();

        Notification::assertSentToTimes($this->owner, BlueprintChanged::class, 1);
        Notification::assertNotSentTo([$this->engineer, $this->worker, $otherOwner], BlueprintChanged::class);
        $link = $this->linkOf($copy->id);
        $this->assertSame(2, $link->pending_count);
        $this->assertSame('Our banana', $copy->refresh()->getTranslation('name', 'en'));
        $this->assertNotSame(2, $copy->max_stems, 'nothing changes in the copy before the client decides');

        // Saving again without a new change tells nobody twice.
        Livewire::test(EditCrop::class, ['record' => $crop->id])->call('save')->assertHasNoFormErrors();
        Notification::assertSentToTimes($this->owner, BlueprintChanged::class, 1);

        app()->setLocale('en');
        $this->decide($link, [__('fields.max_stems') => 'take', __('fields.scientific_name') => 'leave']);
        $this->assertSame(2, $copy->refresh()->max_stems);
        $this->assertNotSame('Musa', $copy->scientific_name);
        $this->assertSame(0, $link->refresh()->pending_count);
    }

    #[Test]
    public function calendar_stages_are_decided_one_by_one_unless_the_counting_differs(): void
    {
        Notification::fake();
        $source = CropCalendar::query()->withoutGlobalScopes()->whereNull('organization_id')->whereNull('crop_variety_id')->where('mode', 'days')->has('stages', '>', 1)->firstOrFail();
        tenancy()->initialize($this->organization);
        $copy = CropCalendar::query()->create(['crop_id' => $source->crop_id, 'mode' => $source->mode, 'reference' => $source->reference, 'notes' => $source->notes]);
        foreach ($source->stages as $stage) {
            $copy->stages()->create($stage->only(['growth_stage_id', 'starts_at', 'ends_at', 'sort']));
        }
        tenancy()->end();
        $link = $this->linkOf($copy->id);

        $this->enterAdmin();
        $page = Livewire::test(EditCropCalendar::class, ['record' => $source->id]);
        $keys = array_keys($page->get('data.stages'));
        $end = $page->get("data.stages.{$keys[0]}.ends_at");
        $page->set("data.stages.{$keys[0]}.ends_at", $end + 7)->set("data.stages.{$keys[1]}.ends_at", $page->get("data.stages.{$keys[1]}.ends_at") + 9)
            ->call('save')->assertHasNoFormErrors();
        Notification::assertSentTo($this->owner, BlueprintChanged::class);

        $labels = array_keys($this->changes($link));
        $this->assertCount(2, $labels);
        $this->decide($link, [$labels[0] => 'take', $labels[1] => 'leave']);
        $this->assertSame($end + 7, $copy->stages()->orderBy('sort')->first()->ends_at);
        $this->assertSame([], $this->changes($link));

        // Days and months cannot be mixed, so moving to months is one decision.
        $source->update(['mode' => 'months']);
        $source->stages()->update(['starts_at' => 1, 'ends_at' => 3]);
        $this->assertCount(1, $changes = $this->changes($link));
        $this->decide($link, [array_key_first($changes) => 'take']);
        $this->assertSame('months', $copy->refresh()->mode->value);
        $this->assertSame([3], $copy->stages()->pluck('ends_at')->unique()->values()->all());
    }

    #[Test]
    #[DataProvider('locales')]
    public function a_client_reviews_changes_on_the_review_page(string $locale): void
    {
        $blueprint = $this->fertilizerBlueprint();
        $plan = $this->start($blueprint);
        $this->engineer->update(['locale' => $locale]);
        $this->enterAdmin();
        $page = Livewire::test(EditFertilizationBlueprint::class, ['record' => $blueprint->id]);
        $key = array_key_first($page->get('data.lines'));
        $page->set("data.lines.{$key}.quantity", 400)->call('save')->assertHasNoFormErrors();
        $this->assertSame(2, PlanBlueprintLine::query()->count(), 'saving the form keeps the lines clients copied');

        $notice = $this->engineer->notifications()->sole();
        $link = $this->linkOf($plan->id);
        $this->assertStringContainsString("/blueprint-updates/{$link->id}", $notice->data['actions'][0]['url']);
        $this->assertSame(0, $this->worker->notifications()->count());

        app()->setLocale($locale);
        $this->enterOrg($this->engineer);
        $change = array_values($this->changes($link))[0];
        Livewire::test(ReviewBlueprintUpdate::class, ['record' => $link->id])
            ->assertSee($change->label)->assertSee(__('fields.your_version'))
            ->call('save')->assertNotified(__('blueprints.choose_first'))
            ->fillForm(["decisions.{$change->id}" => 'take'])
            ->call('save')->assertHasNoFormErrors()->assertNotified(__('blueprints.saved', ['taken' => 1, 'left' => 0]));
        $this->assertSame(3.2, (float) $plan->lines()->firstOrFail()->amounts()->where('land_unit_id', $this->north->id)->value('quantity'));

        $this->enterOrg($this->worker);
        $this->get("/org/{$this->organization->slug}/blueprint-updates/{$link->id}")->assertForbidden();
    }

    #[Test]
    #[DataProvider('locales')]
    public function an_update_says_when_the_amount_came_from_a_soil_test(string $locale): void
    {
        $blueprint = $this->fertilizerBlueprint();
        $plan = $this->start($blueprint);
        $this->enterOrg($this->engineer);
        $line = $plan->lines()->firstOrFail();
        $line->item()->firstOrFail()->update(['n_pct' => 46]);
        $this->subscribe($this->farm, 'basic', ['agri_engineer']);
        MeasurementRange::query()->create(['kind' => 'soil', 'measurement' => 'nitrate_nitrogen', 'low_below' => 20, 'raise_percent' => 10]);
        $test = app(LabTests::class)->create($this->farm, $this->engineer, AnalysisKind::Soil,
            ['land_unit_id' => $this->north->id, 'sampled_on' => today()->toDateString()], ['nitrate_nitrogen' => ['value' => 5]]);
        app(LabTests::class)->review($test, $this->engineer, 'Add nitrogen');
        app(AmountSuggestions::class)->decide($test, $this->engineer, [LabTestSuggestion::query()->sole()->id => 'accepted']);

        $this->enterAdmin();
        $page = Livewire::test(EditFertilizationBlueprint::class, ['record' => $blueprint->id]);
        $page->set('data.lines.'.array_key_first($page->get('data.lines')).'.quantity', 400)->call('save')->assertHasNoFormErrors();

        app()->setLocale($locale);
        $this->enterOrg($this->engineer);
        $link = $this->linkOf($plan->id);
        $note = __('messages.amount_from_test', ['place' => "\u{2068}{$this->north->name}\u{2069}", 'date' => $test->sampled_on->translatedFormat('j F Y')]);
        Livewire::test(ReviewBlueprintUpdate::class, ['record' => $link->id])->assertSee($note);
        $line->amounts()->where('land_unit_id', $this->north->id)->firstOrFail()->update(['quantity' => 9]);
        Livewire::test(ReviewBlueprintUpdate::class, ['record' => $link->id])->assertDontSee($note);
    }

    #[Test]
    public function the_admin_sees_what_clients_changed_and_wrote_themselves(): void
    {
        $blueprint = $this->fertilizerBlueprint();
        $plan = $this->start($blueprint);
        $urea = $plan->lines()->firstOrFail();
        $this->enterOrg($this->engineer);
        $urea->update(['method' => 'foliar']);
        $own = IrrigationPlan::query()->create(['farm_id' => $this->farm->id, 'crop_id' => $this->crop('mango')->id, 'name' => 'Own watering']);
        $own->lines()->create(['method' => 'drip', 'every_days' => 4]);
        $this->enterAdmin();

        $records = ClientRecord::query()->get()->keyBy('id');
        $this->assertCount(2, $records);
        $service = app(ClientRecords::class);
        $this->assertSame(1, $service->differences($records[$plan->id]));
        $this->assertNull($service->differences($records[$own->id]));
        $states = array_count_values(array_column($service->compare($records[$plan->id]), 'state'));
        $this->assertEquals(['changed' => 1, 'same' => 1], $states);
        $this->assertSame($this->engineer->id, $service->history($records[$plan->id])->first()->causer_id);

        app()->setLocale('en');
        $this->get('/admin/client-plans')->assertOk()->assertSee('Own watering')->assertSee($this->organization->name);
        $this->get("/admin/client-plans/{$plan->id}")->assertOk()->assertSee(__('blueprints.states.changed'));
        $this->actingAs($this->owner)->get('/admin/client-plans')->assertForbidden();
    }

    #[Test]
    public function copies_made_before_blueprints_are_linked_without_reporting_old_differences(): void
    {
        $crop = $this->crop('coffee');
        $copy = $crop->customizeFor($this->organization->id);
        $copy->update(['scientific_name' => 'Mine']);
        BlueprintLink::query()->withoutGlobalScopes()->delete();

        app(BlueprintUpdates::class)->linkExisting();

        $link = $this->linkOf($copy->id);
        $this->assertSame([], $this->changes($link));
        $crop->update(['scientific_name' => 'New name']);
        $this->assertCount(1, $this->changes($link));

        $copy->forceDelete();
        $this->assertSame(0, BlueprintLink::query()->withoutGlobalScopes()->count());
    }
}

<?php

namespace Tests\Feature\Analysis;

use App\Domains\Access\Enums\Role;
use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Enums\SuggestionStatus;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Models\LabTestSuggestion;
use App\Domains\Analysis\Models\MeasurementRange;
use App\Domains\Analysis\Services\AmountSuggestions;
use App\Domains\Analysis\Services\LabTests;
use App\Domains\Analysis\Services\MeasurementRanges;
use App\Domains\Analysis\Services\NutrientOverlap;
use App\Domains\Analysis\Services\SalinityAdvice;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Fertilization\Models\FertilizationPlanAmount;
use App\Domains\Fertilization\Models\FertilizationPlanLine;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\Prescription;
use App\Domains\Health\Services\HealthCases;
use App\Domains\Health\Services\Prescriptions;
use App\Domains\Inventory\Enums\ItemType;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Irrigation\Models\IrrigationAsset;
use App\Domains\Irrigation\Models\IrrigationPlan;
use App\Domains\Irrigation\Services\IrrigationSchedule;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Admin\Resources\MeasurementRangeResource\Pages\CreateMeasurementRange;
use App\Filament\Org\Resources\FertilizationPlanResource\Pages\EditFertilizationPlan;
use App\Filament\Org\Resources\IrrigationPlanResource\Pages\EditIrrigationPlan;
use App\Filament\Org\Resources\LabTestResource\Pages\ViewLabTest;
use App\Filament\Org\Resources\PrescriptionResource\Pages\EditPrescription;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Tests that reach the plans: suggested amounts, salt on irrigation plans and the same nutrient given twice. */
class TestsAndPlansTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private LandUnit $field;

    private LandUnit $north;

    private LandUnit $south;

    private InventoryItem $potash;

    private InventoryItem $npk;

    /** @var array<string, User> */
    private array $people = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create(['default_locale' => 'ar']);
        $this->farm = $this->farmFor($this->organization);
        $this->subscribe($this->farm, 'basic', ['agri_doctor', 'agri_engineer']);
        foreach (['owner' => Role::OrgOwner, 'engineer' => Role::AgriEngineer, 'doctor' => Role::AgriDoctor, 'supervisor' => Role::Supervisor] as $key => $role) {
            $this->people[$key] = $this->memberOf($this->organization, $role);
            $this->farm->users()->attach($this->people[$key]->id, ['id' => (string) Str::uuid7()]);
        }
        tenancy()->initialize($this->organization);
        $unit = fn (string $type, string $name, ?string $parent = null) => LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => $type, 'name' => $name, 'parent_id' => $parent]);
        $this->field = $unit('field', 'حقل المانجو');
        $this->north = $unit('block', 'القطعة الشمالية', $this->field->id);
        $this->south = $unit('block', 'القطعة الجنوبية', $this->field->id);
        $item = fn (string $name, array $contents) => InventoryItem::query()->create(['type' => ItemType::Fertilizer, 'name' => $name, 'dimension' => 'mass', 'default_unit' => 'kg', ...$contents]);
        $this->potash = $item('سلفات البوتاسيوم', ['k_pct' => 50]);
        $this->npk = $item('سماد مركب', ['n_pct' => 20, 'p_pct' => 20, 'k_pct' => 20]);
    }

    private function enterPanel(string $who, string $locale = 'ar'): void
    {
        $this->people[$who]->update(['locale' => $locale]);
        $this->actingAs($this->people[$who]->fresh());
        app()->setLocale($locale);
        Filament::setCurrentPanel(Filament::getPanel('org'));
        Filament::setTenant($this->organization);
        tenancy()->initialize($this->organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);
    }

    private function crop(string $code = 'mango'): string
    {
        return Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->firstOrFail()->id;
    }

    /** @param  array<int, array{0: InventoryItem, 1: array<string, float>}>  $lines  each with its amount by land unit id */
    private function plan(array $lines, array $data = []): FertilizationPlan
    {
        $plan = FertilizationPlan::query()->create(['farm_id' => $this->farm->id, 'crop_id' => $this->crop(), 'name' => 'تسميد المانجو', ...$data]);
        foreach ($lines as $i => [$item, $amounts]) {
            $line = $plan->lines()->create(['item_id' => $item->id, 'method' => 'soil', 'sort' => $i]);
            foreach ($amounts as $unit => $quantity) {
                $line->amounts()->create(['land_unit_id' => $unit ?: null, 'quantity' => $quantity, 'unit' => 'kg']);
            }
        }

        return $plan->refresh();
    }

    private function range(string $measurement, array $data, string $kind = 'soil'): MeasurementRange
    {
        return MeasurementRange::query()->create(['kind' => $kind, 'measurement' => $measurement, ...$data]);
    }

    private function soil(array $values, array $data = [], bool $review = true, AnalysisKind $kind = AnalysisKind::Soil): LabTest
    {
        $test = app(LabTests::class)->create($this->farm, $this->people['engineer'], $kind,
            ['land_unit_id' => $this->north->id, 'crop_id' => $this->crop(), 'sampled_on' => today()->subDays(3)->toDateString(), ...$data],
            array_map(fn ($v) => is_array($v) ? $v : ['value' => $v], $values));
        if ($review) {
            app(LabTests::class)->review($test, $this->people['engineer'], 'زيادة البوتاسيوم');
        }

        return $test->refresh();
    }

    private function amount(FertilizationPlan $plan, LandUnit $unit): FertilizationPlanAmount
    {
        return FertilizationPlanAmount::query()->whereIn('fertilization_plan_line_id', $plan->lines()->select('id'))->where('land_unit_id', $unit->id)->firstOrFail();
    }

    /** @return array<string, string|null> amount id => percent */
    private function pending(): array
    {
        return LabTestSuggestion::query()->where('status', 'pending')->pluck('percent', 'fertilization_plan_amount_id')->all();
    }

    #[Test]
    #[DataProvider('locales')]
    public function a_reviewed_test_suggests_amounts_and_a_person_accepts_or_leaves_each(string $locale): void
    {
        $this->range('potassium', ['low_below' => 150, 'raise_percent' => 20]);
        $plan = $this->plan([[$this->potash, [$this->north->id => 10, $this->south->id => 8]]]);
        $plan->approve($this->people['engineer'], null);
        $test = $this->soil(['potassium' => 90], ['land_unit_id' => $this->field->id], review: false);
        $this->assertSame([], $this->pending(), 'nothing is suggested before the review');

        $this->enterPanel('engineer', $locale);
        Livewire::test(ViewLabTest::class, ['record' => $test->id])->assertDontSee(__('sections.suggested_amounts'))
            ->callAction('review', ['advice' => 'زيادة البوتاسيوم'])->assertHasNoActionErrors();
        $this->assertCount(2, $this->pending());
        $this->assertSame(10.0, (float) $this->amount($plan, $this->north)->quantity, 'the plan has not changed');

        Livewire::test(EditFertilizationPlan::class, ['record' => $plan->id])->assertOk()->assertSee(__('sections.suggestions_waiting'))->assertSee('/lab-tests/'.$test->id);
        $ids = LabTestSuggestion::query()->pluck('id', 'fertilization_plan_amount_id');
        Livewire::test(ViewLabTest::class, ['record' => $test->id])
            ->assertSee(__('sections.suggested_amounts'))->assertSee($this->potash->name)->assertSee('+20%')
            ->callAction('decide_amounts', [])->assertNotified(__('messages.choose_amounts_first'));
        Livewire::test(ViewLabTest::class, ['record' => $test->id])
            ->callAction('decide_amounts', ['decisions' => [
                $ids[$this->amount($plan, $this->north)->id] => 'accepted', $ids[$this->amount($plan, $this->south)->id] => 'left',
            ]])->assertHasNoActionErrors()->assertNotified(__('messages.amounts_decided', ['accepted' => 1, 'left' => 1]));

        $this->assertSame(12.0, (float) $this->amount($plan, $this->north)->quantity);
        $this->assertSame(8.0, (float) $this->amount($plan, $this->south)->quantity);
        $this->assertSame('changed', $plan->refresh()->approvalState(), 'an approved plan has to be approved again');
        Livewire::test(ViewLabTest::class, ['record' => $test->id])->assertActionHidden('decide_amounts')
            ->assertSee(__('enums.suggestion_status.accepted'))->assertSee(__('enums.suggestion_status.left'))->assertSee($this->people['engineer']->name);
        Livewire::test(EditFertilizationPlan::class, ['record' => $plan->id])->assertDontSee(__('sections.suggestions_waiting'));

        // Writing the advice again doesn't add 20% a second time.
        app(LabTests::class)->review($test->refresh(), $this->people['engineer'], 'نص آخر');
        $this->assertSame([], $this->pending());
    }

    #[Test]
    public function only_amounts_the_test_is_about_are_suggested(): void
    {
        $this->range('potassium', ['low_below' => 150, 'raise_percent' => 20]);
        $this->range('phosphorus', ['low_below' => 10]);
        $urea = InventoryItem::query()->create(['type' => ItemType::Fertilizer, 'name' => 'يوريا', 'dimension' => 'mass', 'default_unit' => 'kg', 'n_pct' => 46]);
        $plan = $this->plan([[$this->potash, [$this->north->id => 10, $this->south->id => 8, $this->field->id => 5]], [$urea, [$this->north->id => 3]]]);
        $this->plan([[$this->potash, [$this->north->id => 10]]], ['crop_id' => $this->crop('coffee'), 'name' => 'بن']);
        $this->plan([[$this->potash, [$this->north->id => 10]]], ['is_active' => false, 'name' => 'قديمة']);

        $this->soil(['potassium' => 90, 'phosphorus' => 2]);
        $this->assertSame([$this->amount($plan, $this->north)->id => '20.00'], $this->pending());
    }

    #[Test]
    public function nothing_is_suggested_without_a_percentage_or_an_add_on(): void
    {
        $range = $this->range('potassium', ['low_below' => 150, 'high_above' => 300, 'raise_percent' => 20]);
        $plan = $this->plan([[$this->potash, [$this->north->id => 10]]]);
        $this->soil(['potassium' => 200]);
        $this->soil(['potassium' => 400]);
        $this->assertSame([], $this->pending());

        $range->update(['reduce_percent' => 25]);
        $this->soil(['potassium' => 400]);
        $this->assertSame(['-25.00'], array_values($this->pending()));
        $this->assertSame(7.5, LabTestSuggestion::query()->with('amount')->firstOrFail()->suggested());

        LabTestSuggestion::query()->delete();
        $basic = $this->farmFor($this->organization);
        $this->subscribe($basic, 'basic');
        $plan->update(['farm_id' => $basic->id]);
        $test = $this->soil(['potassium' => 90], review: false);
        $test->update(['farm_id' => $basic->id, 'land_unit_id' => null]);
        app(LabTests::class)->review($test, $this->people['owner'], 'نص');
        $this->assertSame([], $this->pending());
    }

    #[Test]
    #[DataProvider('locales')]
    public function a_product_with_one_low_and_one_high_nutrient_gets_no_amount(string $locale): void
    {
        $this->range('potassium', ['low_below' => 150, 'raise_percent' => 20]);
        $this->range('phosphorus', ['high_above' => 30, 'reduce_percent' => 50]);
        $plan = $this->plan([[$this->npk, [$this->north->id => 10]]]);
        $test = $this->soil(['potassium' => 90, 'phosphorus' => 60]);
        $this->assertSame([null], array_values($this->pending()));

        $this->enterPanel('engineer', $locale);
        $id = LabTestSuggestion::query()->value('id');
        Livewire::test(ViewLabTest::class, ['record' => $test->id])->assertSee(__('messages.amount_reasons_disagree'));
        $this->assertSame(['accepted' => 0, 'left' => 0, 'skipped' => 1], app(AmountSuggestions::class)->decide($test, $this->people['engineer'], [$id => 'accepted']));
        $this->assertSame(10.0, (float) $this->amount($plan, $this->north)->quantity);
        $this->assertSame(1, app(AmountSuggestions::class)->decide($test, $this->people['engineer'], [$id => 'left'])['left']);
    }

    #[Test]
    public function newer_tests_replace_older_suggestions_and_changed_numbers_drop_them(): void
    {
        $this->range('potassium', ['low_below' => 150, 'raise_percent' => 20]);
        $plan = $this->plan([[$this->potash, [$this->north->id => 10]]]);
        $old = $this->soil(['potassium' => 90], ['sampled_on' => today()->subMonth()->toDateString()]);
        $new = $this->soil(['potassium' => 95]);
        $this->assertSame([$new->id], LabTestSuggestion::query()->pluck('lab_test_id')->all());
        app(LabTests::class)->review($old, $this->people['engineer'], 'مراجعة متأخرة');
        $this->assertSame([$new->id], LabTestSuggestion::query()->pluck('lab_test_id')->all());

        app(LabTests::class)->update($new, [], ['potassium' => ['value' => 200]]);
        $this->assertSame([], $this->pending());

        // The suggestion is worked out from what the plan says when it is accepted.
        app(LabTests::class)->update($new->refresh(), [], ['potassium' => ['value' => 90]]);
        app(LabTests::class)->review($new, $this->people['engineer'], 'نص');
        $this->amount($plan, $this->north)->update(['quantity' => 20]);
        $id = LabTestSuggestion::query()->value('id');
        app(AmountSuggestions::class)->decide($new, $this->people['engineer'], [$id => 'accepted']);
        $this->assertSame(24.0, (float) $this->amount($plan, $this->north)->quantity);
        $this->assertSame(1, app(AmountSuggestions::class)->decide($new, $this->people['engineer'], [$id => 'accepted'])['skipped']);
        $line = $plan->lines()->firstOrFail()->id;
        $this->assertSame([$line], array_keys(app(AmountSuggestions::class)->acceptedIn([$line])));
        $this->amount($plan, $this->north)->update(['quantity' => 15]);
        $this->assertSame([], app(AmountSuggestions::class)->acceptedIn([$line]), 'a later change by hand is not from the test');

        // An amount removed before anyone decided takes its suggestion off the page.
        $another = $this->soil(['potassium' => 90], ['sampled_on' => today()->toDateString()]);
        $this->assertCount(1, app(AmountSuggestions::class)->of($another));
        $this->amount($plan, $this->north)->delete();
        $this->assertCount(0, app(AmountSuggestions::class)->of($another));
        $this->assertSame(SuggestionStatus::Accepted, app(AmountSuggestions::class)->of($new)->firstOrFail()->status);
    }

    #[Test]
    public function people_who_cannot_change_plans_only_read_the_suggestions(): void
    {
        $this->range('potassium', ['low_below' => 150, 'raise_percent' => 20]);
        $this->plan([[$this->potash, [$this->north->id => 10]]]);
        $test = $this->soil(['potassium' => 90]);
        $this->enterPanel('supervisor');
        Livewire::test(ViewLabTest::class, ['record' => $test->id])->assertOk()
            ->assertSee(__('sections.suggested_amounts'))->assertActionHidden('decide_amounts');
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_superadmin_sets_the_percentages(string $locale): void
    {
        tenancy()->end();
        $admin = User::factory()->platformAdmin()->create(['locale' => $locale]);
        $this->actingAs($admin);
        app()->setLocale($locale);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(CreateMeasurementRange::class)
            ->fillForm(['kind' => 'soil', 'measurement' => 'ph', 'low_below' => 6])->assertFormFieldHidden('raise_percent')
            ->fillForm(['measurement' => 'potassium', 'low_below' => 150, 'raise_percent' => 201, 'reduce_percent' => 100])
            ->assertFormFieldVisible('raise_percent')->assertSee(__('fields.fertilizer_change_help'))
            ->call('create')->assertHasFormErrors(['raise_percent', 'reduce_percent'])
            ->fillForm(['raise_percent' => 20, 'reduce_percent' => null])->call('create')->assertHasNoFormErrors();
        $this->assertSame('20.00', MeasurementRange::query()->sole()->raise_percent);
        $this->get('/admin/measurement-ranges')->assertOk()->assertSee('+20%');
    }

    #[Test]
    #[DataProvider('locales')]
    public function salt_shows_on_the_irrigation_plan_with_the_water_to_drain(string $locale): void
    {
        $well = IrrigationAsset::query()->create(['farm_id' => $this->farm->id, 'type' => 'well', 'name' => 'البئر الشرقية']);
        $plan = IrrigationPlan::query()->create(['farm_id' => $this->farm->id, 'crop_id' => $this->crop(), 'name' => 'ري المانجو', 'land_unit_id' => $this->north->id]);
        $plan->lines()->create(['method' => 'drip', 'every_days' => 3, 'irrigation_asset_id' => $well->id]);
        $this->soil(['salinity' => ['value' => 5, 'method' => 'saturated_paste']], ['land_unit_id' => $this->field->id]);
        $this->soil(['salinity' => ['value' => 9, 'method' => 'saturated_paste']], ['land_unit_id' => $this->south->id]);
        $this->soil(['salinity' => 2], ['irrigation_asset_id' => $well->id], kind: AnalysisKind::Water);
        $advice = fn () => (new SalinityAdvice(app()->make(MeasurementRanges::class), app(IrrigationSchedule::class)))->forPlan($plan->refresh());
        $this->assertSame([], $advice(), 'without a range nothing counts as high');

        $this->range('salinity', ['high_above' => 2, 'method' => 'saturated_paste']);
        $this->enterPanel('engineer', $locale);
        $found = $advice();
        $this->assertCount(2, $found);
        $this->assertStringContainsString('5 dS/m', $found[0]);
        $this->assertStringContainsString('25', $found[1]); // 2 / (5 × 2 − 2)
        Livewire::test(EditIrrigationPlan::class, ['record' => $plan->id])->assertOk()->assertSee(__('sections.salinity_advice'))->assertSee($found[0])->assertSee($found[1]);

        $this->range('salinity', ['high_above' => 1.5], 'water');
        $this->assertCount(3, $advice());
        MeasurementRange::query()->where('kind', 'soil')->update(['high_above' => 0.5]);
        $this->assertContains(__('messages.salinity_leaching_impossible', ['source' => "\u{2068}البئر الشرقية\u{2069}"]), $advice());
    }

    private function prescription(array $lines): Prescription
    {
        $case = app(HealthCases::class)->open($this->farm, $this->people['doctor'], ['target' => 'area', 'land_unit_id' => $this->north->id, 'severity' => 'moderate', 'description' => 'اصفرار']);
        $case->update(['crop_id' => $this->crop()]);
        $draft = app(Prescriptions::class)->draft(HealthCase::query()->findOrFail($case->id), $this->people['doctor']);
        foreach ($lines as $item) {
            $draft->lines()->create(['item_id' => $item->id, 'name' => $item->name, 'dose' => 3, 'dose_unit' => 'g_per_l', 'method' => 'spray']);
        }

        return $draft->refresh();
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_doctor_and_the_engineer_are_warned_about_the_same_nutrient(string $locale): void
    {
        $plan = $this->plan([[$this->potash, [$this->field->id => 10]]]);
        $draft = $this->prescription([$this->npk]);
        $overlap = app(NutrientOverlap::class);
        $this->enterPanel('doctor', $locale);
        $this->assertCount(1, $overlap->forPrescription($draft));
        $this->assertStringContainsString(__('enums.nutrient.k_pct'), $overlap->forPrescription($draft)[0]);
        $this->assertStringNotContainsString(__('enums.nutrient.n_pct'), $overlap->forPrescription($draft)[0]);
        $this->assertSame([], $overlap->forPlan($plan), 'a draft gives nothing yet');

        Livewire::test(EditPrescription::class, ['record' => $draft->id])->assertOk()->assertSee(__('sections.same_nutrient_twice'))->assertSee($overlap->forPrescription($draft)[0])
            ->mountAction('sign')->assertSee(__('sections.same_nutrient_twice'))
            ->callMountedAction()->assertHasNoActionErrors()->assertNotified(__('messages.prescription_signed'));

        $this->enterPanel('engineer', $locale);
        $this->assertCount(1, $overlap->forPlan($plan));
        Livewire::test(EditFertilizationPlan::class, ['record' => $plan->id])->assertOk()->assertSee(__('sections.same_nutrient_twice'))->assertSee($overlap->forPlan($plan)[0]);

        // Another area, another crop or an inactive plan is not the same dose.
        $this->amount($plan, $this->field)->update(['land_unit_id' => $this->south->id]);
        $this->assertSame([], $overlap->forPlan($plan->refresh()));
        $this->assertSame([], $overlap->forPrescription($draft->refresh()));
        FertilizationPlanLine::query()->firstOrFail()->amounts()->update(['land_unit_id' => $this->north->id]);
        $this->assertCount(1, $overlap->forPlan($plan->refresh()));
        $plan->update(['is_active' => false]);
        $this->assertSame([], $overlap->forPrescription($draft->refresh()));
        $plan->update(['is_active' => true]);
        app(Prescriptions::class)->cancel($draft->refresh());
        $this->assertSame([], $overlap->forPlan($plan->refresh()));
    }
}

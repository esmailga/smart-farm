<?php

namespace Tests\Feature\Analysis;

use App\Domains\Access\Enums\Role;
use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Enums\LabMethod;
use App\Domains\Analysis\Enums\Level;
use App\Domains\Analysis\Enums\Measurement;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Models\LabTestFile;
use App\Domains\Analysis\Models\MeasurementRange;
use App\Domains\Analysis\Services\LabTests;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Admin\Resources\MeasurementRangeResource\Pages\CreateMeasurementRange;
use App\Filament\Admin\Resources\MeasurementRangeResource\Pages\EditMeasurementRange;
use App\Filament\Org\Resources\LabTestResource\Pages\CreateLabTest;
use App\Filament\Org\Resources\LabTestResource\Pages\EditLabTest;
use App\Filament\Org\Resources\LabTestResource\Pages\ListLabTests;
use App\Filament\Org\Resources\LabTestResource\Pages\ViewLabTest;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class LabTestsTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $owner;

    private LandUnit $block;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create(['default_locale' => 'ar']);
        $this->farm = $this->farmFor($this->organization);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner);
        tenancy()->initialize($this->organization);
        $this->block = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'قطعة أ']);
        tenancy()->end();
    }

    private function member(Role $role, bool $onFarm = true): User
    {
        $user = $this->memberOf($this->organization, $role);
        if ($onFarm) {
            $this->farm->users()->attach($user->id, ['id' => (string) Str::uuid7()]);
        }

        return $user;
    }

    private function enterPanel(User $user, string $locale = 'ar'): void
    {
        $this->actingAs($user);
        app()->setLocale($locale);
        Filament::setCurrentPanel(Filament::getPanel('org'));
        Filament::setTenant($this->organization);
        tenancy()->initialize($this->organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);
    }

    private function mango(): string
    {
        return Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', 'mango')->firstOrFail()->id;
    }

    /** @param array<string, mixed> $sample */
    private function soil(array $results = [], array $sample = []): LabTest
    {
        tenancy()->initialize($this->organization);

        return app(LabTests::class)->create($this->farm, $this->owner, AnalysisKind::Soil, [
            'land_unit_id' => $this->block->id, 'sampled_on' => today()->toDateString(), 'depth_from_cm' => 0, 'depth_to_cm' => 30, ...$sample,
        ], $results)->refresh();
    }

    /** @return array<string, mixed> the reading of one measurement */
    private function reading(LabTest $test, Measurement $measurement): array
    {
        app()->forgetInstance(LabTests::class);

        return collect(app(LabTests::class)->readings($test->load('results')))->firstWhere('measurement', $measurement);
    }

    #[Test]
    #[DataProvider('locales')]
    public function an_engineer_records_a_soil_test_with_results_and_files(string $locale): void
    {
        Storage::fake(config('filesystems.default'));
        $this->enterPanel($this->member(Role::AgriEngineer), $locale);

        Livewire::test(CreateLabTest::class)
            ->fillForm(['kind' => 'soil', 'farm_id' => $this->farm->id])
            ->fillForm([
                'land_unit_id' => $this->block->id, 'crop_id' => $this->mango(), 'lab_name' => 'مختبر صنعاء',
                'depth_from_cm' => 0, 'depth_to_cm' => 30, 'spots' => 12, 'texture' => 'loam', 'field_check' => ['drainage' => 'slow'],
                'results' => ['soil' => ['ph' => ['value' => '7.8'], 'phosphorus' => ['value' => '6.5', 'method' => 'olsen']]],
                'report' => UploadedFile::fake()->create('report.pdf', 20, 'application/pdf'),
                'photos' => [UploadedFile::fake()->image('soil.jpg')],
            ])
            ->call('create')->assertHasNoFormErrors();

        $test = LabTest::query()->with(['results', 'files'])->firstOrFail();
        $this->assertSame('to_review', $test->state());
        $this->assertSame(['drainage' => 'slow'], $test->field_check);
        $this->assertEqualsCanonicalizing(['ph', 'phosphorus'], $test->results->map(fn ($r) => $r->measurement->value)->all());
        $this->assertSame(LabMethod::Olsen, $test->results->firstWhere('measurement', Measurement::Phosphorus)->method);
        $this->assertEqualsCanonicalizing([LabTestFile::REPORT, LabTestFile::PHOTO], $test->files->pluck('type')->all());
        $test->files->each(fn (LabTestFile $file) => Storage::disk($file->disk)->assertExists($file->path));

        Livewire::test(ViewLabTest::class, ['record' => $test->id])->assertOk()
            ->assertSee(__('enums.measurement.phosphorus'))->assertSee(__('fields.range_not_set'))
            ->assertSee(__('enums.field_check_answer.drainage.slow'))->assertDontSee(__('enums.test_level.low'));
    }

    #[Test]
    #[DataProvider('locales')]
    public function water_and_leaf_tests_can_be_recorded(string $locale): void
    {
        $this->enterPanel($this->owner, $locale);

        Livewire::test(CreateLabTest::class)
            ->fillForm(['kind' => 'water', 'farm_id' => $this->farm->id])
            ->assertFormFieldHidden('depth_from_cm')->assertFormFieldHidden('crop_id')->assertFormFieldVisible('irrigation_asset_id')
            ->fillForm(['results' => ['water' => ['salinity' => ['value' => '2.4']]]])
            ->call('create')->assertHasNoFormErrors();

        Livewire::test(CreateLabTest::class)
            ->fillForm(['kind' => 'leaf', 'farm_id' => $this->farm->id])
            ->fillForm(['results' => ['leaf' => ['nitrogen' => ['value' => '1.4']]]])
            ->call('create')->assertHasFormErrors(['crop_id' => 'required'])
            ->fillForm(['crop_id' => $this->mango()])
            ->call('create')->assertHasNoFormErrors();

        $this->assertSame(['leaf', 'water'], LabTest::query()->get()->map(fn (LabTest $t) => $t->kind->value)->sort()->values()->all());
        $this->assertSame(__('fields.water_source_unknown'), LabTest::query()->where('kind', 'water')->firstOrFail()->place());
    }

    #[Test]
    #[DataProvider('locales')]
    public function impossible_values_are_refused_in_the_form(string $locale): void
    {
        $this->enterPanel($this->owner, $locale);

        Livewire::test(CreateLabTest::class)
            ->fillForm(['kind' => 'soil', 'farm_id' => $this->farm->id])
            ->fillForm(['sampled_on' => today()->addDays(3)->toDateString(), 'depth_from_cm' => 30, 'depth_to_cm' => 10,
                'results' => ['soil' => ['ph' => ['value' => '78']]]])
            ->call('create')
            ->assertHasFormErrors(['sampled_on', 'depth_to_cm', 'results.soil.ph.value']);
        $this->assertSame(0, LabTest::query()->count());
    }

    #[Test]
    public function the_service_refuses_places_on_another_farm_and_bad_numbers(): void
    {
        $other = $this->farmFor($this->organization);
        tenancy()->initialize($this->organization);
        $elsewhere = LandUnit::query()->create(['farm_id' => $other->id, 'type' => 'block', 'name' => 'B']);

        foreach ([[[], ['land_unit_id' => $elsewhere->id]], [['ph' => ['value' => 15]], []], [['ph' => ['value' => -1]], []]] as [$results, $sample]) {
            try {
                $this->soil($results, $sample);
                $this->fail('Expected a validation error.');
            } catch (ValidationException) {
                $this->assertSame(0, LabTest::query()->count());
            }
        }
    }

    #[Test]
    #[DataProvider('locales')]
    public function a_supervisor_records_samples_but_not_results(string $locale): void
    {
        $this->enterPanel($this->member(Role::Supervisor), $locale);

        Livewire::test(CreateLabTest::class)
            ->fillForm(['kind' => 'soil', 'farm_id' => $this->farm->id])
            ->assertFormFieldDoesNotExist('results.soil.ph.value')->assertFormFieldHidden('report')
            ->fillForm(['land_unit_id' => $this->block->id])
            ->set('data.results.soil.ph.value', '7')->set('data.texture', 'clay')
            ->call('create')->assertHasNoFormErrors();

        $test = LabTest::query()->with('results')->firstOrFail();
        $this->assertSame('awaiting_results', $test->state());
        $this->assertNull($test->texture);
        Livewire::test(ViewLabTest::class, ['record' => $test->id])->assertOk()->assertActionHidden('review')->assertActionHidden('edit');
        Livewire::test(EditLabTest::class, ['record' => $test->id])->assertForbidden();
    }

    #[Test]
    public function each_role_can_do_only_its_part(): void
    {
        $test = $this->soil(['ph' => ['value' => 7]]);
        $empty = $this->soil();
        $this->enterPanel($this->owner);
        $expected = [ // view, create, update, review
            [Role::FarmManager, [true, true, true, false]],
            [Role::AgriEngineer, [true, true, true, true]],
            [Role::AgriDoctor, [true, true, true, true]],
            [Role::Supervisor, [true, true, false, false]],
            [Role::Worker, [false, false, false, false]],
            [Role::Viewer, [true, false, false, false]],
        ];
        foreach ($expected as [$role, $can]) {
            $user = $this->member($role);
            $this->assertSame($can, [$user->can('view', $test), $user->can('create', LabTest::class), $user->can('update', $test), $user->can('review', $test)], $role->value);
        }
        $this->assertTrue($this->owner->can('review', $test));
        $this->assertFalse($this->owner->can('review', $empty));
        $this->assertFalse($this->member(Role::AgriEngineer, onFarm: false)->can('view', $test));
    }

    #[Test]
    #[DataProvider('locales')]
    public function advice_is_marked_when_numbers_change_after_the_review(string $locale): void
    {
        $test = $this->soil(['phosphorus' => ['value' => 6, 'method' => 'olsen']]);
        $this->enterPanel($this->member(Role::AgriDoctor), $locale);

        Livewire::test(ViewLabTest::class, ['record' => $test->id])
            ->callAction('review', ['advice' => ''])->assertHasActionErrors(['advice' => 'required']);
        Livewire::test(ViewLabTest::class, ['record' => $test->id])
            ->callAction('review', ['advice' => 'أضف الفوسفور'])->assertHasNoActionErrors();
        $this->assertSame('reviewed', $test->refresh()->state());

        // Saving without touching the sample or its numbers keeps the review.
        Livewire::test(EditLabTest::class, ['record' => $test->id])
            ->assertFormSet(['results.soil.phosphorus.value' => '6', 'results.soil.phosphorus.method' => 'olsen'])
            ->fillForm(['notes' => 'x'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('reviewed', $test->refresh()->state());

        Livewire::test(EditLabTest::class, ['record' => $test->id])
            ->fillForm(['results' => ['soil' => ['phosphorus' => ['value' => '16', 'method' => 'olsen']]]])->call('save')->assertHasNoFormErrors();
        $this->assertSame('changed_since_review', $test->refresh()->state());
        Livewire::test(ViewLabTest::class, ['record' => $test->id])->assertSee(__('messages.lab_test_changed_since_review'));

        Livewire::test(ViewLabTest::class, ['record' => $test->id])->callAction('review', ['advice' => 'يكفي'])->assertHasNoActionErrors();
        $this->assertSame('reviewed', $test->refresh()->state());
    }

    #[Test]
    public function clearing_a_number_removes_it(): void
    {
        $test = $this->soil(['ph' => ['value' => 7], 'salinity' => ['value' => 1]]);
        app(LabTests::class)->update($test, [], ['ph' => ['value' => 0], 'salinity' => ['value' => '']]);

        $this->assertSame(['ph' => 0.0], $test->results()->get()->mapWithKeys(fn ($r) => [$r->measurement->value => (float) $r->value])->all());
    }

    #[Test]
    public function the_closest_range_labels_a_number_and_other_methods_are_not_used(): void
    {
        $range = fn (array $data) => MeasurementRange::query()->create(['kind' => 'soil', 'measurement' => 'phosphorus', ...$data]);
        $mango = $this->mango();
        $olsen = $this->soil(['phosphorus' => ['value' => 12, 'method' => 'olsen']], ['crop_id' => $mango]);
        $unknown = $this->soil(['phosphorus' => ['value' => 12]], ['crop_id' => $mango]);
        $level = fn (LabTest $test) => $this->reading($test, Measurement::Phosphorus)['level'];

        $this->assertNull($level($olsen));
        $range(['method' => 'olsen', 'low_below' => 10, 'high_above' => 25]);
        $this->assertSame(Level::Suitable, $level($olsen));
        $this->assertNull($level($unknown));
        $range(['method' => 'bray', 'low_below' => 50]);
        $this->assertSame(Level::Suitable, $level($olsen));
        $range(['low_below' => 20]);
        $this->assertSame(Level::Low, $level($unknown));
        $this->assertSame(Level::Suitable, $level($olsen));
        $range(['method' => 'olsen', 'crop_id' => $mango, 'high_above' => 11]);
        $this->assertSame(Level::High, $level($olsen));
        // A water range never labels soil.
        MeasurementRange::query()->create(['kind' => 'water', 'measurement' => 'ph', 'low_below' => 7]);
        $this->assertNull($this->reading($this->soil(['ph' => ['value' => 6]]), Measurement::Ph)['level']);
    }

    #[Test]
    public function the_limits_themselves_are_suitable(): void
    {
        $range = new MeasurementRange(['low_below' => 6, 'high_above' => 7.5]);

        $this->assertSame([Level::Low, Level::Suitable, Level::Suitable, Level::High], array_map($range->levelOf(...), [5.99, 6.0, 7.5, 7.51]));
    }

    #[Test]
    public function the_earlier_number_comes_from_the_same_place_depth_and_method(): void
    {
        $days = fn (int $ago) => ['sampled_on' => today()->subDays($ago)->toDateString()];
        $this->soil(['phosphorus' => ['value' => 5, 'method' => 'olsen']], $days(300));
        $this->soil(['phosphorus' => ['value' => 8, 'method' => 'olsen']], $days(200));
        $this->soil(['phosphorus' => ['value' => 90, 'method' => 'bray']], $days(100));
        $this->soil(['phosphorus' => ['value' => 91, 'method' => 'olsen']], [...$days(90), 'depth_from_cm' => 30, 'depth_to_cm' => 60]);
        $this->soil(['phosphorus' => ['value' => 92, 'method' => 'olsen']], [...$days(80), 'land_unit_id' => null]);
        $latest = $this->soil(['phosphorus' => ['value' => 11, 'method' => 'olsen']]);

        $this->assertSame(['value' => 8.0, 'date' => $days(200)['sampled_on']], $this->reading($latest, Measurement::Phosphorus)['previous']);
    }

    #[Test]
    public function files_open_only_for_people_who_can_see_the_test(): void
    {
        Storage::fake(config('filesystems.default'));
        $test = $this->soil(['ph' => ['value' => 7]]);
        app(LabTests::class)->addFiles($test, $this->owner, LabTestFile::REPORT, [UploadedFile::fake()->create('r.pdf', 5, 'application/pdf')]);
        $file = $test->files()->firstOrFail();
        $viewer = $this->member(Role::Viewer);
        $worker = $this->member(Role::Worker);
        $otherFarm = $this->farmFor($this->organization);
        $elsewhere = $this->farmFor($otherOrganization = Organization::factory()->create());
        $stranger = $this->memberOf($otherOrganization, Role::OrgOwner);
        tenancy()->end();

        $this->actingAs($viewer)->get(route('farms.lab-test-files.show', [$this->farm->id, $file->id]))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($worker)->get(route('farms.lab-test-files.show', [$this->farm->id, $file->id]))->assertForbidden();
        $this->actingAs($this->owner)->get(route('farms.lab-test-files.show', [$otherFarm->id, $file->id]))->assertNotFound();
        $this->actingAs($stranger)->get(route('farms.lab-test-files.show', [$elsewhere->id, $file->id]))->assertNotFound();
        $this->assertContains($this->actingAs($stranger)->get(route('farms.lab-test-files.show', [$this->farm->id, $file->id]))->getStatusCode(), [403, 404]);
    }

    #[Test]
    #[DataProvider('locales')]
    public function a_new_report_replaces_the_old_and_photos_are_limited(string $locale): void
    {
        Storage::fake(config('filesystems.default'));
        $test = $this->soil(['ph' => ['value' => 7]]);
        $tests = app(LabTests::class);
        $tests->addFiles($test, $this->owner, LabTestFile::REPORT, [UploadedFile::fake()->create('old.pdf', 5, 'application/pdf')]);
        $tests->addFiles($test, $this->owner, LabTestFile::PHOTO, array_map(fn (int $i) => UploadedFile::fake()->image("{$i}.jpg"), range(1, LabTests::MAX_PHOTOS)));
        $old = $test->files()->where('type', LabTestFile::REPORT)->firstOrFail();
        $photo = $test->files()->where('type', LabTestFile::PHOTO)->firstOrFail();
        $this->enterPanel($this->owner, $locale);

        // One photo too many: nothing is saved and nothing is deleted.
        Livewire::test(EditLabTest::class, ['record' => $test->id])
            ->fillForm(['notes' => 'lost', 'remove_files' => [$old->id], 'photos' => [UploadedFile::fake()->image('extra.jpg')]])
            ->call('save')->assertHasFormErrors(['photos']);
        $this->assertNull($test->refresh()->notes);
        Storage::disk($old->disk)->assertExists($old->path);

        Livewire::test(EditLabTest::class, ['record' => $test->id])
            ->fillForm(['remove_files' => [$photo->id], 'photos' => [UploadedFile::fake()->image('extra.jpg')], 'report' => UploadedFile::fake()->create('new.pdf', 5, 'application/pdf')])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame(['new.pdf'], $test->files()->where('type', LabTestFile::REPORT)->pluck('name')->all());
        $this->assertSame(LabTests::MAX_PHOTOS, $test->files()->where('type', LabTestFile::PHOTO)->count());
        Storage::disk($old->disk)->assertMissing($old->path);
    }

    #[Test]
    public function other_organizations_and_farms_stay_out_of_the_list(): void
    {
        $mine = $this->soil(['ph' => ['value' => 7]]);
        $hiddenFarm = $this->farmFor($this->organization);
        $hidden = app(LabTests::class)->create($hiddenFarm, $this->owner, AnalysisKind::Water, ['sampled_on' => today()->toDateString()]);
        $other = Organization::factory()->create();
        $theirFarm = $this->farmFor($other);
        tenancy()->initialize($other);
        $theirs = app(LabTests::class)->create($theirFarm, $this->memberOf($other, Role::OrgOwner), AnalysisKind::Water, ['sampled_on' => today()->toDateString()]);

        $this->enterPanel($this->member(Role::AgriEngineer));
        Livewire::test(ListLabTests::class)->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$hidden, $theirs]);
        $this->enterPanel($this->owner);
        Livewire::test(ListLabTests::class)->assertCanSeeTableRecords([$mine, $hidden])->assertCanNotSeeTableRecords([$theirs]);
    }

    #[Test]
    public function a_farm_whose_subscription_ended_is_read_only(): void
    {
        $test = $this->soil(['ph' => ['value' => 7]]);
        $this->subscribe($this->farm, 'basic', [], ['status' => 'expired', 'starts_at' => now()->subYear(), 'ends_at' => now()->subMonths(3)]);
        $this->enterPanel($this->owner);

        $this->assertTrue($this->owner->can('view', $test));
        $this->assertFalse($this->owner->can('update', $test));
        $this->assertFalse($this->owner->can('review', $test));
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_superadmin_sets_ranges_and_duplicates_are_refused(string $locale): void
    {
        $this->actingAs(User::factory()->platformAdmin()->create(['locale' => $locale]));
        app()->setLocale($locale);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $form = fn (array $data) => Livewire::test(CreateMeasurementRange::class)
            ->fillForm(['kind' => 'soil'])->fillForm(['measurement' => 'phosphorus'])->fillForm($data)->call('create');

        $form([])->assertHasFormErrors(['low_below']);
        $form(['low_below' => 20, 'high_above' => 10])->assertHasFormErrors(['high_above']);
        $form(['method' => 'olsen', 'low_below' => 10, 'high_above' => 25])->assertHasNoFormErrors();
        $form(['method' => 'olsen', 'high_above' => 30])->assertHasFormErrors(['measurement'])->assertSee(__('messages.measurement_range_exists'));
        $form(['high_above' => 30])->assertHasNoFormErrors();

        $range = MeasurementRange::query()->where('method', 'olsen')->firstOrFail();
        Livewire::test(EditMeasurementRange::class, ['record' => $range->id])
            ->fillForm(['low_below' => 12])->call('save')->assertHasNoFormErrors();
        $this->assertSame('12.0000', $range->refresh()->low_below);
        $this->assertSame(LabMethod::Olsen, $range->method);
        // Moving it to a measurement with no lab method must drop the old method.
        Livewire::test(EditMeasurementRange::class, ['record' => $range->id])
            ->fillForm(['kind' => 'water'])->fillForm(['measurement' => 'ph'])->call('save')->assertHasNoFormErrors();
        $this->assertNull($range->refresh()->method);
    }

    #[Test]
    public function only_the_superadmin_opens_the_ranges_page(): void
    {
        $this->actingAs($this->owner)->get('/admin/measurement-ranges')->assertForbidden();
    }
}

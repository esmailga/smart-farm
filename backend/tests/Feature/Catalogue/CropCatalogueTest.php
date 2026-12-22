<?php

namespace Tests\Feature\Catalogue;

use App\Domains\Access\Enums\Role;
use App\Domains\Billing\Models\Feature;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\CropVariety;
use App\Domains\Catalogue\Models\GrowthStage;
use App\Domains\Catalogue\Models\Rootstock;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Plant;
use App\Domains\Irrigation\Models\IrrigationPlan;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Admin\Resources\CropResource\Pages\EditCrop;
use App\Filament\Admin\Resources\CropResource\Pages\ListCrops as AdminListCrops;
use App\Filament\Admin\Resources\CropResource\RelationManagers\VarietiesRelationManager;
use App\Filament\Org\Resources\CropResource\Pages\CreateCrop;
use App\Filament\Org\Resources\CropResource\Pages\EditCrop as OrgEditCrop;
use App\Filament\Org\Resources\CropResource\Pages\ListCrops;
use App\Filament\Org\Resources\CropResource\RelationManagers\GrowthStagesRelationManager;
use App\Models\User;
use Database\Seeders\CropCatalogueSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class CropCatalogueTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create();
        $this->farm = $this->farmFor($this->organization);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner);
    }

    private function crop(string $code): Crop
    {
        return Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->firstOrFail();
    }

    private function variety(string $crop, string $code): CropVariety
    {
        return CropVariety::query()->withoutGlobalScopes()->whereNull('organization_id')
            ->where('crop_id', $this->crop($crop)->id)->where('code', $code)->firstOrFail();
    }

    private function url(string $path = ''): string
    {
        return "/farms/{$this->farm->id}{$path}";
    }

    private function enterPanel(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('org'));
        Filament::setTenant($this->organization);
        tenancy()->initialize($this->organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);
    }

    #[Test]
    public function the_launch_catalogue_is_seeded_in_both_languages_with_artwork(): void
    {
        $crops = Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->get();
        $this->assertCount(18, $crops);
        $this->assertEqualsCanonicalizing(CropCatalogueSeeder::codes(), $crops->pluck('code')->all());

        foreach ($crops as $crop) {
            $this->assertFileExists(public_path("images/crops/{$crop->code}.svg"));
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $crop->getTranslation('name', 'ar'));
            $this->assertNotSame('', $crop->getTranslation('name', 'en'));
            $this->assertGreaterThanOrEqual(2, CropVariety::query()->withoutGlobalScopes()->where('crop_id', $crop->id)->count(), $crop->code);
            $this->assertGreaterThanOrEqual(4, GrowthStage::query()->where('crop_id', $crop->id)->count(), $crop->code);
        }

        $this->assertSame('عديني', $this->variety('coffee', 'udaini')->getTranslation('name', 'ar'));
        $this->assertSame('leaf', $this->crop('qat')->harvest_part->value);
        $this->assertTrue(Rootstock::query()->withoutGlobalScopes()->where('crop_id', $this->crop('orange')->id)->exists());
    }

    #[Test]
    public function existing_installs_get_the_new_vegetables_and_keep_what_the_admin_changed(): void
    {
        $new = ['zucchini', 'chili', 'carrot', 'eggplant'];
        $newConditions = ['phytophthora_blight', 'chili_leaf_curl', 'cucurbit_fruit_fly', 'verticillium_wilt', 'carrot_leaf_blight', 'carrot_soft_rot', 'root_forking_cracking'];

        // Back to how an install looked before these crops were added.
        DB::table('crops')->whereIn('code', $new)->delete();
        DB::table('health_conditions')->whereIn('code', $newConditions)->delete();
        $this->basicCropLimit()->update(['limit_value' => 14]);
        $this->crop('mango')->update(['name_translations' => ['ar' => 'منجا', 'en' => 'Mango']]);
        $links = fn (string $condition): array => DB::table('health_condition_crops')
            ->join('health_conditions', 'health_conditions.id', '=', 'health_condition_id')->join('crops', 'crops.id', '=', 'crop_id')
            ->where('health_conditions.code', $condition)->pluck('crops.code')->all();
        $this->assertNotContains('zucchini', $links('powdery_mildew'));

        $migration = require database_path('migrations/2026_12_22_100000_add_zucchini_chili_carrot_eggplant.php');
        $migration->up();
        $migration->up(); // running twice adds nothing twice

        foreach ($new as $code) {
            $this->assertContains($code, $links('powdery_mildew'));
            $this->assertTrue(DB::table('crop_calendars')->where('crop_id', $this->crop($code)->id)->exists(), $code);
        }
        $this->assertSame(['carrot'], $links('carrot_leaf_blight'));
        $this->assertSame([], $links('aphids'), 'conditions for every crop stay that way');
        $this->assertSame('root', $this->crop('carrot')->harvest_part->value);
        $this->assertSame('منجا', $this->crop('mango')->getTranslation('name', 'ar'));
        $this->assertSame(18, (int) $this->basicCropLimit()->value('limit_value'));

        // A limit the admin chose is kept.
        $this->basicCropLimit()->update(['limit_value' => 5]);
        $migration->up();
        $this->assertSame(5, (int) $this->basicCropLimit()->value('limit_value'));
    }

    private function basicCropLimit(): Builder
    {
        return DB::table('package_features')
            ->where('package_id', DB::table('packages')->where('code', 'basic')->value('id'))
            ->where('feature_id', DB::table('features')->where('code', 'limits.max_crops')->value('id'));
    }

    #[Test]
    public function seeding_again_keeps_what_the_admin_changed(): void
    {
        $mango = $this->crop('mango');
        $mango->update(['name_translations' => ['ar' => 'منجا', 'en' => 'Mango']]);
        $before = Crop::query()->withoutGlobalScopes()->count();

        $this->seed(CropCatalogueSeeder::class);

        $this->assertSame('منجا', $mango->fresh()->getTranslation('name', 'ar'));
        $this->assertSame($before, Crop::query()->withoutGlobalScopes()->count());
    }

    #[Test]
    public function organizations_see_global_crops_their_own_and_their_customised_copies(): void
    {
        $other = Organization::factory()->create();
        Crop::query()->create(['organization_id' => $other->id, 'code' => 'papaya', 'name_translations' => ['ar' => 'بابايا', 'en' => 'Papaya'], 'category' => 'fruit', 'lifecycle' => 'perennial', 'harvest_part' => 'fruit']);
        Crop::query()->create(['organization_id' => $this->organization->id, 'code' => 'guava', 'name_translations' => ['ar' => 'جوافة', 'en' => 'Guava'], 'category' => 'fruit', 'lifecycle' => 'perennial', 'harvest_part' => 'fruit']);

        $coffee = $this->crop('coffee');
        $copy = $coffee->customizeFor($this->organization->id);
        $copy->update(['name_translations' => ['ar' => 'بن يافعي', 'en' => 'Yafei coffee']]);
        $this->assertSame($copy->id, $coffee->customizeFor($this->organization->id)->id, 'one copy per organization');

        app()->setLocale('en');
        $options = collect(app(CropCatalogue::class)->options($this->organization->id))->keyBy('code');

        $this->assertCount(19, $options);
        $this->assertArrayHasKey('guava', $options->all());
        $this->assertArrayNotHasKey('papaya', $options->all());
        // The copy shows under the global id, so plants keep pointing at one crop.
        $this->assertSame($coffee->id, $options['coffee']['id']);
        $this->assertSame('Yafei coffee', $options['coffee']['name']);

        // Other organizations still see the platform version.
        app(CropCatalogue::class)->flush();
        $theirs = collect(app(CropCatalogue::class)->options($other->id))->keyBy('code');
        $this->assertSame('Coffee (Arabica)', $theirs['coffee']['name']);
        $this->assertSame('Coffee (Arabica)', $coffee->fresh()->getTranslation('name', 'en'));
    }

    #[Test]
    #[DataProvider('locales')]
    public function a_plant_gets_a_crop_variety_and_rootstock(string $locale): void
    {
        app()->setLocale($locale);
        $orange = $this->crop('orange');
        $valencia = $this->variety('orange', 'valencia');
        $rootstock = Rootstock::query()->withoutGlobalScopes()->where('crop_id', $orange->id)->where('code', 'sour_orange')->firstOrFail();

        $response = $this->actingAs($this->owner)->withSession(['locale' => $locale])->postJson($this->url('/plants').'?lang='.$locale, [
            'longitude' => 44.2, 'latitude' => 15.35,
            'crop_id' => $orange->id, 'crop_variety_id' => $valencia->id, 'rootstock_id' => $rootstock->id,
        ])->assertCreated();

        $response->assertJsonPath('plant.crop.code', 'orange')
            ->assertJsonPath('plant.crop.name', $orange->getTranslation('name', $locale))
            ->assertJsonPath('plant.variety_name', $valencia->getTranslation('name', $locale))
            ->assertJsonPath('plant.rootstock_name', $rootstock->getTranslation('name', $locale));

        // A variety of another crop is refused with a translated message.
        $plantId = $response->json('plant.id');
        $message = $this->patchJson($this->url("/plants/{$plantId}").'?lang='.$locale, ['crop_variety_id' => $this->variety('mango', 'taimour')->id])
            ->assertUnprocessable()->assertJsonValidationErrors('crop_variety_id')->json('errors.crop_variety_id.0');
        $locale === 'ar' ? $this->assertMatchesRegularExpression('/\p{Arabic}/u', $message) : $this->assertStringContainsString('crop', $message);

        // Changing the crop clears the variety and rootstock of the old one.
        $this->patchJson($this->url("/plants/{$plantId}"), ['crop_id' => $this->crop('mango')->id])->assertOk()
            ->assertJsonPath('plant.crop.code', 'mango')->assertJsonPath('plant.crop_variety_id', null)->assertJsonPath('plant.rootstock_id', null);
    }

    #[Test]
    public function crops_of_other_organizations_and_hidden_crops_cannot_be_chosen(): void
    {
        $other = Organization::factory()->create();
        $theirs = Crop::query()->create(['organization_id' => $other->id, 'code' => 'papaya', 'name_translations' => ['ar' => 'بابايا', 'en' => 'Papaya'], 'category' => 'fruit', 'lifecycle' => 'perennial', 'harvest_part' => 'fruit']);

        $this->actingAs($this->owner)->postJson($this->url('/plants'), ['longitude' => 44.2, 'latitude' => 15.35, 'crop_id' => $theirs->id])
            ->assertUnprocessable()->assertJsonValidationErrors('crop_id');

        $grape = $this->crop('grape');
        $plant = $this->postJson($this->url('/plants'), ['longitude' => 44.2, 'latitude' => 15.35, 'crop_id' => $grape->id])->assertCreated()->json('plant.id');

        // The organization hides grapes: existing plants keep them, new plants cannot use them.
        $grape->customizeFor($this->organization->id)->update(['is_active' => false]);
        app(CropCatalogue::class)->flush();

        $this->patchJson($this->url("/plants/{$plant}"), ['crop_id' => $grape->id, 'notes' => 'still grapes'])->assertOk()->assertJsonPath('plant.crop.code', 'grape');
        $this->postJson($this->url('/plants'), ['longitude' => 44.2, 'latitude' => 15.35, 'crop_id' => $grape->id])
            ->assertUnprocessable()->assertJsonValidationErrors('crop_id');
    }

    #[Test]
    public function the_package_caps_how_many_different_crops_a_farm_grows(): void
    {
        $subscription = $this->subscribe($this->farm);
        $feature = Feature::query()->where('code', 'limits.max_crops')->firstOrFail();
        $subscription->package->featureValues()->where('feature_id', $feature->id)->update(['limit_value' => 2]);
        app(Entitlements::class)->flush();

        $this->actingAs($this->owner);
        foreach (['mango', 'banana', 'mango'] as $code) {
            $this->postJson($this->url('/plants'), ['longitude' => 44.2, 'latitude' => 15.35, 'crop_id' => $this->crop($code)->id])->assertCreated();
        }
        $this->postJson($this->url('/plants'), ['longitude' => 44.2, 'latitude' => 15.35, 'crop_id' => $this->crop('coffee')->id])
            ->assertUnprocessable()->assertJsonValidationErrors('crop_id');

        // Changing all banana plants to coffee keeps the farm at two crops.
        $bananas = Plant::query()->where('crop_id', $this->crop('banana')->id)->pluck('id')->all();
        $this->postJson($this->url('/plants/bulk'), ['ids' => $bananas, 'action' => 'crop', 'crop_id' => $this->crop('coffee')->id])->assertOk();
        $this->assertSame(0, Plant::query()->where('crop_id', $this->crop('banana')->id)->count());
    }

    #[Test]
    public function a_selection_gets_a_crop_in_bulk_and_the_map_knows_it(): void
    {
        $this->actingAs($this->owner);
        $ids = collect(range(1, 3))->map(fn ($i) => $this->postJson($this->url('/plants'), ['longitude' => 44.2 + $i / 10000, 'latitude' => 15.35])->json('plant.id'))->all();
        $coffee = $this->crop('coffee');
        $udaini = $this->variety('coffee', 'udaini');

        $this->postJson($this->url('/plants/bulk'), ['ids' => $ids, 'action' => 'crop', 'crop_id' => $coffee->id, 'crop_variety_id' => $udaini->id])
            ->assertOk()->assertJsonPath('updated', 3);
        $this->postJson($this->url('/plants/bulk'), ['ids' => $ids, 'action' => 'crop', 'crop_id' => $coffee->id, 'crop_variety_id' => $this->variety('mango', 'kent')->id])
            ->assertUnprocessable();

        $features = $this->getJson($this->url('/map/features'))->assertOk()->json('plants.features');
        $this->assertSame([$coffee->id], array_values(array_unique(array_column(array_column($features, 'properties'), 'crop'))));
        $this->assertSame([$udaini->id], array_values(array_unique(array_column(array_column($features, 'properties'), 'variety'))));

        $page = $this->get($this->url('/map'))->assertOk();
        $crops = collect($page->viewData('page')['props']['options']['crops']);
        $this->assertCount(18, $crops);
        $this->assertNotEmpty($crops->firstWhere('code', 'coffee')['varieties']);
    }

    #[Test]
    public function the_grid_generator_plants_the_chosen_crop(): void
    {
        $dates = $this->crop('date_palm');
        $this->actingAs($this->owner)->postJson($this->url('/plants/grid'), [
            'geometry' => ['type' => 'Polygon', 'coordinates' => [[[44.2, 15.35], [44.2005, 15.35], [44.2005, 15.3503], [44.2, 15.3503], [44.2, 15.35]]]],
            'row_spacing' => 8, 'plant_spacing' => 8, 'crop_id' => $dates->id, 'crop_variety_id' => $this->variety('date_palm', 'majraf')->id, 'commit' => true,
        ])->assertCreated();

        $this->assertGreaterThan(0, Plant::query()->count());
        $this->assertSame(0, Plant::query()->where(fn ($q) => $q->whereNull('crop_id')->orWhere('crop_id', '!=', $dates->id))->count());
    }

    #[Test]
    public function imported_plants_match_crops_by_code_or_name_in_either_language(): void
    {
        $csv = "\xEF\xBB\xBFlatitude,longitude,المحصول,الصنف\n"
            ."15.35,44.2,بن عربي,عديني\n"
            ."15.3501,44.2001,coffee,Dawairi\n"
            ."15.3502,44.2002,Mango,\n"
            ."15.3503,44.2003,kiwi,\n"
            ."15.3504,44.2004,mango,عديني\n"
            ."15.3505,44.2005,,عديني\n";

        $preview = $this->actingAs($this->owner)->post($this->url('/plants/import'), ['file' => UploadedFile::fake()->createWithContent('plants.csv', $csv)], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(3, $preview->json('valid'));
        $this->assertSame([5, 6, 7], array_column($preview->json('errors'), 'line'));
        $this->assertStringContainsString('kiwi', $preview->json('errors.0.message'));

        $this->post($this->url('/plants/import'), ['file' => UploadedFile::fake()->createWithContent('plants.csv', $csv), 'commit' => 1, 'skip_invalid' => 1], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('count', 3);

        $this->assertSame(2, Plant::query()->where('crop_variety_id', '!=', null)->where('crop_id', $this->crop('coffee')->id)->count());
        $this->assertSame(1, Plant::query()->where('crop_id', $this->crop('mango')->id)->whereNull('crop_variety_id')->count());
    }

    #[Test]
    public function the_admin_sees_global_varieties_of_a_crop(): void
    {
        $this->actingAs(User::factory()->platformAdmin()->create());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $coffee = $this->crop('coffee');
        $own = CropVariety::query()->create(['organization_id' => $this->organization->id, 'crop_id' => $coffee->id, 'name_translations' => ['ar' => 'خاص', 'en' => 'Own']]);

        Livewire::test(VarietiesRelationManager::class, ['ownerRecord' => $coffee, 'pageClass' => EditCrop::class])
            ->assertCanSeeTableRecords([$this->variety('coffee', 'udaini')])
            ->assertCanNotSeeTableRecords([$own]);

        Livewire::test(AdminListCrops::class)->searchTable('Coffee')
            ->assertCanSeeTableRecords([$coffee])->assertCanNotSeeTableRecords([$this->crop('mango')]);
    }

    #[Test]
    public function owners_add_their_own_crops_and_workers_cannot(): void
    {
        $this->actingAs($this->owner);
        app()->setLocale('ar');
        $this->enterPanel();

        Livewire::test(CreateCrop::class)
            ->fillForm(['code' => 'guava', 'name_translations' => ['ar' => 'جوافة', 'en' => 'Guava'], 'category' => 'fruit', 'lifecycle' => 'perennial', 'harvest_part' => 'fruit'])
            ->call('create')->assertHasNoFormErrors();
        $this->assertDatabaseHas('crops', ['code' => 'guava', 'organization_id' => $this->organization->id]);

        // A code the platform already uses is refused (imports match crops by code).
        Livewire::test(CreateCrop::class)
            ->fillForm(['code' => 'mango', 'name_translations' => ['ar' => 'مانجو', 'en' => 'Mango 2'], 'category' => 'fruit', 'lifecycle' => 'perennial', 'harvest_part' => 'fruit'])
            ->call('create')->assertHasFormErrors(['code']);

        // Platform crops are listed; customising one makes the organization's copy.
        Livewire::test(ListCrops::class)
            ->assertCanSeeTableRecords([$this->crop('qat'), $this->crop('mango')])
            ->callTableAction('customize', $this->crop('qat'));
        $this->assertDatabaseHas('crops', ['base_id' => $this->crop('qat')->id, 'organization_id' => $this->organization->id]);

        // Search works in Arabic.
        Livewire::test(ListCrops::class)->searchTable('موز')
            ->assertCanSeeTableRecords([$this->crop('banana')])->assertCanNotSeeTableRecords([$this->crop('mango')]);

        $worker = $this->memberOf($this->organization, Role::Worker);
        $this->actingAs($worker)->get("/org/{$this->organization->slug}/crops/create")->assertForbidden();
        $this->actingAs($worker)->get("/org/{$this->organization->slug}/crops/{$this->crop('mango')->id}/edit")->assertForbidden();
    }

    #[Test]
    public function an_organization_writes_the_growth_stages_of_its_own_crops_only(): void
    {
        $this->actingAs($this->owner);
        $this->enterPanel();
        $own = Crop::query()->create(['code' => 'zucchini', 'name_translations' => ['ar' => 'كوسا', 'en' => 'Zucchini'],
            'category' => 'vegetable', 'lifecycle' => 'annual', 'harvest_part' => 'fruit']);
        $copy = $this->crop('mango')->customizeFor($this->organization->id);

        $this->assertTrue(GrowthStagesRelationManager::canViewForRecord($own, OrgEditCrop::class));
        $this->assertFalse(GrowthStagesRelationManager::canViewForRecord($copy, OrgEditCrop::class), 'a customised copy uses the platform stages');
        $this->assertFalse(GrowthStagesRelationManager::canViewForRecord($this->crop('mango'), OrgEditCrop::class));

        $stage = ['bbch_code' => '6', 'sort' => 1, 'name_translations' => ['ar' => 'الإزهار', 'en' => 'Flowering']];
        $manager = fn () => Livewire::test(GrowthStagesRelationManager::class, ['ownerRecord' => $own, 'pageClass' => OrgEditCrop::class]);
        $manager()->callTableAction('create', data: $stage)->assertHasNoTableActionErrors();
        $record = GrowthStage::query()->where('crop_id', $own->id)->sole();
        $manager()->callTableAction('create', data: $stage)->assertHasTableActionErrors(['bbch_code']);

        // A stage in use stays; an unused one can go.
        $plan = IrrigationPlan::query()->create(['farm_id' => $this->farm->id, 'crop_id' => $own->id, 'name' => 'Zucchini']);
        $plan->lines()->create(['method' => 'drip', 'every_days' => 2, 'growth_stage_id' => $record->id, 'sort' => 0]);
        $manager()->callTableAction('delete', $record)->assertNotified(__('messages.growth_stage_in_use'));
        $this->assertModelExists($record);
        $plan->lines()->delete();
        $manager()->callTableAction('delete', $record);
        $this->assertModelMissing($record);

        $this->get("/org/{$this->organization->slug}/crops/{$own->id}/edit")->assertOk()
            ->assertSeeLivewire(GrowthStagesRelationManager::class);
    }
}

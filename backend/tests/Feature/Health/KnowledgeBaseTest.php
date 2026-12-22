<?php

namespace Tests\Feature\Health;

use App\Domains\Access\Enums\Role;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Health\Models\HealthCondition;
use App\Domains\Health\Models\Symptom;
use App\Domains\Health\Services\KnowledgeBase;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Admin\Resources\HealthConditionResource\Pages\EditHealthCondition as AdminEditCondition;
use App\Filament\Org\Pages\SymptomChecker;
use App\Filament\Org\Resources\HealthConditionResource\Pages\CreateHealthCondition;
use App\Filament\Org\Resources\HealthConditionResource\Pages\ListHealthConditions;
use App\Filament\Org\Resources\HealthConditionResource\Pages\ViewHealthCondition;
use App\Filament\Org\Resources\InventoryItemResource\Pages\CreateInventoryItem;
use App\Filament\Org\Resources\SymptomResource\Pages\CreateSymptom;
use App\Filament\Shared\TreatmentsRelationManager;
use App\Models\User;
use Database\Seeders\HealthKnowledgeSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class KnowledgeBaseTest extends TestCase
{
    private Organization $organization;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create();
        $this->farmFor($this->organization);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner);
    }

    private function condition(string $code): HealthCondition
    {
        return HealthCondition::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->firstOrFail();
    }

    private function symptom(string $code): Symptom
    {
        return Symptom::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->firstOrFail();
    }

    private function crop(string $code): string
    {
        return Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->value('id');
    }

    private function enterPanel(?Organization $organization = null): void
    {
        $organization ??= $this->organization;
        Filament::setCurrentPanel(Filament::getPanel('org'));
        Filament::setTenant($organization);
        tenancy()->initialize($organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($organization->id);
    }

    /** @return list<string> condition codes, best first */
    private function check(?string $crop, array $symptoms, ?string $organizationId = null): array
    {
        $ids = array_map(fn (string $code) => $this->symptom($code)->id, $symptoms);
        $results = app(KnowledgeBase::class)->check($organizationId ?? $this->organization->id, $crop ? $this->crop($crop) : null, $ids);

        return array_map(fn (array $r) => $r['condition']->code, $results);
    }

    #[Test]
    public function the_starter_knowledge_base_is_seeded_bilingual_and_marked_for_review(): void
    {
        $conditions = HealthCondition::query()->withoutGlobalScopes()->whereNull('organization_id')->with(['symptomLinks', 'treatments.lines'])->get();
        $this->assertGreaterThanOrEqual(30, $conditions->count());
        $this->assertGreaterThanOrEqual(50, Symptom::query()->withoutGlobalScopes()->count());

        foreach ($conditions as $condition) {
            $this->assertTrue($condition->needs_review, $condition->code);
            $this->assertNotEmpty($condition->getTranslation('name', 'ar', false), $condition->code);
            $this->assertNotEmpty($condition->getTranslation('name', 'en', false), $condition->code);
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $condition->getTranslation('management', 'ar', false), $condition->code);
            $this->assertGreaterThanOrEqual(2, $condition->symptomLinks->count(), $condition->code);
            $this->assertNotEmpty($condition->treatments, $condition->code);
        }

        // Every launch crop has conditions of its own.
        foreach (['mango', 'banana', 'orange', 'date_palm', 'grape', 'pomegranate', 'coffee', 'tomato', 'potato', 'onion', 'cucumber', 'sweet_pepper', 'zucchini', 'chili', 'carrot', 'eggplant'] as $crop) {
            $specific = $conditions->filter(fn ($c) => $c->cropLinks()->where('crop_id', $this->crop($crop))->exists());
            $this->assertNotEmpty($specific, $crop);
        }

        // Re-seeding adds nothing twice and keeps an admin's edits.
        $this->condition('sigatoka')->update(['needs_review' => false]);
        $this->seed(HealthKnowledgeSeeder::class);
        $this->assertSame($conditions->count(), HealthCondition::query()->withoutGlobalScopes()->count());
        $this->assertFalse($this->condition('sigatoka')->needs_review);
    }

    #[Test]
    public function the_symptom_checker_ranks_the_likely_conditions_for_the_crop(): void
    {
        $this->assertSame('late_blight', $this->check('potato', ['leaf_water_soaked', 'leaf_mould_underside'])[0]);
        $this->assertSame('anthracnose', $this->check('mango', ['fruit_dark_sunken_spots', 'flower_blackening'])[0]);
        $this->assertSame('spider_mites', $this->check('cucumber', ['leaf_stippling', 'leaf_webbing'])[0]);
        $this->assertSame('coffee_leaf_rust', $this->check('coffee', ['leaf_orange_pustules', 'leaf_drop'])[0]);

        $this->assertSame('cucurbit_fruit_fly', $this->check('zucchini', ['fruit_stings', 'fruit_larvae'])[0]);
        $this->assertSame('chili_leaf_curl', $this->check('chili', ['leaf_curl', 'plant_stunted', 'leaf_small_pale'])[0]);
        $this->assertSame('verticillium_wilt', $this->check('eggplant', ['leaf_wilting', 'leaf_edge_scorch', 'leaf_yellowing_old'])[0]);
        $this->assertSame('root_forking_cracking', $this->check('carrot', ['root_forked'])[0]);

        // Conditions of other crops are left out; conditions without crops apply to any crop.
        $mango = $this->check('mango', ['leaf_water_soaked', 'leaf_mould_underside']);
        $this->assertNotContains('late_blight', $mango);
        $this->assertContains('spider_mites', $this->check('date_palm', ['leaf_stippling']));

        // Results explain themselves: what matched and the telltale signs still to check.
        app()->setLocale('en');
        $result = app(KnowledgeBase::class)->check($this->organization->id, $this->crop('tomato'), [$this->symptom('leaf_curl')->id]);
        $leafCurl = collect($result)->firstWhere('condition.code', 'tomato_leaf_curl');
        $this->assertNotNull($leafCurl);
        $this->assertContains('Leaves curled, cupped or crinkled', $leafCurl['matched']);
        $this->assertContains('Stunted, weak growth', $leafCurl['missing']);
        $this->assertLessThanOrEqual(KnowledgeBase::MAX_RESULTS, count($result));

        $this->assertSame([], $this->check('tomato', []));
    }

    #[Test]
    public function organizations_customise_conditions_with_their_symptoms_crops_and_treatments(): void
    {
        $global = $this->condition('powdery_mildew');
        $copy = $global->customizeFor($this->organization->id);

        $this->assertSame($global->id, $copy->base_id);
        $this->assertEqualsCanonicalizing($global->symptomLinks()->pluck('symptom_id')->all(), $copy->symptomLinks()->pluck('symptom_id')->all());
        $this->assertEqualsCanonicalizing($global->cropLinks()->pluck('crop_id')->all(), $copy->cropLinks()->pluck('crop_id')->all());
        $this->assertSame($global->treatments()->count(), $copy->treatments()->count());
        $this->assertSame(
            $global->treatments()->withCount('lines')->get()->sum('lines_count'),
            $copy->treatments()->withCount('lines')->get()->sum('lines_count'),
        );
        // Customising again returns the same copy.
        $this->assertSame($copy->id, $global->customizeFor($this->organization->id)->id);

        // The copy replaces the global one in what the organization sees, keyed by the root id.
        $copy->symptomLinks()->where('symptom_id', $this->symptom('leaf_white_powder')->id)->delete();
        $copy->symptomLinks()->create(['symptom_id' => $this->symptom('leaf_drop')->id, 'weight' => 5]);
        $visible = app(KnowledgeBase::class)->conditions($this->organization->id);
        $this->assertSame($copy->id, $visible->get($global->id)?->id);
        $this->assertNotContains('powdery_mildew', $this->check('grape', ['leaf_white_powder']));

        // Other organizations still see the platform version.
        $other = Organization::factory()->create();
        app(KnowledgeBase::class)->flush();
        $this->assertSame('powdery_mildew', $this->check('grape', ['leaf_white_powder'], $other->id)[0]);
    }

    #[Test]
    #[DataProvider('locales')]
    public function owners_add_conditions_with_weighted_symptoms_and_treatments(string $locale): void
    {
        $this->actingAs($this->owner);
        app()->setLocale($locale);
        $this->enterPanel();

        Livewire::test(CreateSymptom::class)
            ->fillForm(['code' => 'bark_white_spots', 'affected_part' => 'trunk', 'name_translations' => ['ar' => 'بقع بيضاء على اللحاء', 'en' => 'White spots on bark']])
            ->call('create')->assertHasNoFormErrors();
        $own = Symptom::query()->where('code', 'bark_white_spots')->firstOrFail();
        $this->assertSame($this->organization->id, $own->organization_id);

        // A code the platform already uses is refused.
        Livewire::test(CreateSymptom::class)
            ->fillForm(['code' => 'leaf_curl', 'affected_part' => 'leaf', 'name_translations' => ['ar' => 'تجعد', 'en' => 'Curl']])
            ->call('create')->assertHasFormErrors(['code']);

        Livewire::test(CreateHealthCondition::class)
            ->fillForm([
                'code' => 'qat_white_scale', 'type' => 'pest',
                'name_translations' => ['ar' => 'القشرية البيضاء على القات', 'en' => 'White scale on qat'],
                'crop_ids' => [$this->crop('qat')],
                'symptomLinks' => [
                    ['symptom_id' => $own->id, 'weight' => 5],
                    ['symptom_id' => $this->symptom('leaf_yellowing_old')->id, 'weight' => 2],
                ],
            ])
            ->call('create')->assertHasNoFormErrors();

        $condition = HealthCondition::query()->where('code', 'qat_white_scale')->firstOrFail();
        $this->assertSame($this->organization->id, $condition->organization_id);
        $this->assertSame([$this->crop('qat')], $condition->cropLinks()->pluck('crop_id')->all());
        $this->assertSame(5, $condition->symptomLinks()->where('symptom_id', $own->id)->value('weight'));

        Livewire::test(TreatmentsRelationManager::class, ['ownerRecord' => $condition, 'pageClass' => CreateHealthCondition::class])
            ->callTableAction('create', data: [
                'kind' => 'chemical', 'name_translations' => ['ar' => 'رش الزيت', 'en' => 'Oil spray'],
                'lines' => [['active_ingredient' => 'Mineral oil', 'method' => 'spray', 'dose_min' => 10, 'dose_max' => 15, 'dose_unit' => 'ml_per_l', 'repeats' => 2, 'interval_days' => 14]],
            ])->assertHasNoTableActionErrors();
        $line = $condition->treatments()->firstOrFail()->lines()->firstOrFail();
        $this->assertSame('Mineral oil', $line->active_ingredient);

        // The checker finds the organization's own condition.
        app(KnowledgeBase::class)->flush();
        $results = app(KnowledgeBase::class)->check($this->organization->id, $this->crop('qat'), [$own->id]);
        $this->assertSame('qat_white_scale', $results[0]['condition']->code ?? null);
        $this->assertSame([], app(KnowledgeBase::class)->check(Organization::factory()->create()->id, $this->crop('qat'), [$own->id]));
    }

    #[Test]
    public function global_conditions_are_read_in_the_organization_and_changed_only_by_the_platform(): void
    {
        $this->actingAs($this->owner);
        $this->enterPanel();
        $global = $this->condition('fruit_flies');

        Livewire::test(ListHealthConditions::class)->searchTable('fruit_flies')->assertCanSeeTableRecords([$global])
            ->filterTable('crop', $this->crop('date_palm'))->assertCanNotSeeTableRecords([$global]);
        Livewire::test(ViewHealthCondition::class, ['record' => $global->id])
            ->assertSee('Ceratitis capitata')->assertActionVisible('customize')->assertActionHidden('edit');
        $this->get("/org/{$this->organization->slug}/health-conditions/{$global->id}/edit")->assertForbidden();
        Livewire::test(TreatmentsRelationManager::class, ['ownerRecord' => $global, 'pageClass' => ViewHealthCondition::class])
            ->assertTableActionHidden('create');

        // Platform admins edit the global row and clear the review flag.
        $admin = User::factory()->platformAdmin()->create();
        $this->actingAs($admin);
        tenancy()->end();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(AdminEditCondition::class, ['record' => $global->id])
            ->fillForm(['needs_review' => false])->call('save')->assertHasNoFormErrors();
        $this->assertFalse($global->fresh()->needs_review);
    }

    #[Test]
    public function only_managers_doctors_and_engineers_use_the_checker_and_change_the_knowledge_base(): void
    {
        foreach ([Role::FarmManager, Role::AgriDoctor, Role::AgriEngineer] as $role) {
            $user = $this->memberOf($this->organization, $role);
            $this->actingAs($user)->get("/org/{$this->organization->slug}/symptom-checker")->assertOk();
            $this->enterPanel();
            $this->assertTrue($user->can('create', Symptom::class), $role->value);
            tenancy()->end();
        }
        foreach ([Role::Worker, Role::Supervisor, Role::Viewer] as $role) {
            $user = $this->memberOf($this->organization, $role);
            $this->actingAs($user)->get("/org/{$this->organization->slug}/symptom-checker")->assertForbidden();
            $this->enterPanel();
            $this->assertFalse($user->can('create', HealthCondition::class), $role->value);
            tenancy()->end();
        }
    }

    #[Test]
    public function the_symptom_checker_page_shows_ranked_results(): void
    {
        $this->actingAs($this->owner);
        app()->setLocale('ar');
        $this->enterPanel();

        Livewire::test(SymptomChecker::class)
            ->assertSee(__('web.symptom_checker.pick_symptoms'))
            ->set('data.crop_id', $this->crop('potato'))
            ->set('data.symptoms', [$this->symptom('leaf_water_soaked')->id, $this->symptom('leaf_mould_underside')->id])
            ->assertSee('اللفحة المتأخرة')
            ->assertSee(__('web.symptom_checker.disclaimer'));
    }

    #[Test]
    public function pesticides_record_registration_toxicity_and_re_entry_hours(): void
    {
        $this->actingAs($this->owner);
        $this->enterPanel();

        Livewire::test(CreateInventoryItem::class)
            ->fillForm([
                'type' => 'pesticide', 'name' => 'Copper 50 WP', 'dimension' => 'mass', 'default_unit' => 'kg',
                'active_ingredient' => 'Copper oxychloride', 'registration_number' => 'YE-123', 'formulation' => 'WP',
                'toxicity_class' => 'iii', 'phi_days' => 7, 'rei_hours' => 24,
            ])
            ->call('create')->assertHasNoFormErrors();

        $item = InventoryItem::query()->where('name', 'Copper 50 WP')->firstOrFail();
        $this->assertSame(24, $item->rei_hours);
        $this->assertSame('YE-123', $item->registration_number);
        $this->assertSame('iii', $item->toxicity_class->value);
    }
}

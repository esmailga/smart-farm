<?php

namespace Tests\Feature\Reference;

use App\Domains\Access\Enums\Role;
use App\Domains\Reference\Exceptions\UnitConversionException;
use App\Domains\Reference\Models\Unit;
use App\Domains\Reference\Models\UnitOverride;
use App\Domains\Reference\Policies\UnitOverridePolicy;
use App\Domains\Reference\Services\UnitConverter;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Org\Resources\UnitOverrideResource\Pages\CreateUnitOverride;
use Filament\Facades\Filament;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class LocalUnitSizesTest extends TestCase
{
    private Unit $local;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->local = Unit::query()->create([
            'code' => 'test_local_area',
            'dimension' => 'area',
            'name_translations' => ['ar' => 'وحدة محلية', 'en' => 'Local unit'],
            'symbol_translations' => ['ar' => 'وحدة', 'en' => 'lu'],
            'to_base_factor' => '40',
            'to_base_offset' => '0',
            'is_adjustable' => true,
        ]);
    }

    #[Test]
    public function farm_value_beats_organization_value_beats_platform_default(): void
    {
        $organization = Organization::factory()->create();
        $farmWithOwnValue = $this->farmFor($organization);
        $otherFarm = $this->farmFor($organization);
        $converter = app(UnitConverter::class);

        $this->assertSame('400', $converter->toBase(10, 'test_local_area', $organization->id, $otherFarm->id)->baseValue);

        $this->override($organization, null, '44');
        $this->override($organization, $farmWithOwnValue->id, '50');
        $converter->flush();

        $this->assertSame('500', $converter->toBase(10, 'test_local_area', $organization->id, $farmWithOwnValue->id)->baseValue);
        $this->assertSame('440', $converter->toBase(10, 'test_local_area', $organization->id, $otherFarm->id)->baseValue);
        $this->assertSame('440', $converter->toBase(10, 'test_local_area', $organization->id)->baseValue);
        // Another organization still uses the platform default.
        $this->assertSame('400', $converter->toBase(10, 'test_local_area', Organization::factory()->create()->id)->baseValue);
        // Conversions in the other direction use the same size.
        $this->assertSame('2', $converter->convert(100, 'm2', 'test_local_area', $organization->id, $farmWithOwnValue->id));
    }

    #[Test]
    public function fixed_units_cannot_be_overridden(): void
    {
        $organization = Organization::factory()->create();

        $this->expectException(UnitConversionException::class);

        UnitOverride::query()->create([
            'unit_id' => Unit::query()->where('code', 'ha')->value('id'),
            'organization_id' => $organization->id,
            'to_base_factor' => '5000',
        ]);
    }

    #[Test]
    public function a_farm_value_must_use_a_farm_of_the_same_organization(): void
    {
        $organization = Organization::factory()->create();
        $foreignFarm = $this->farmFor(Organization::factory()->create());

        $this->expectException(\LogicException::class);

        $this->override($organization, $foreignFarm->id, '50');
    }

    #[Test]
    public function who_can_set_which_size(): void
    {
        $organization = Organization::factory()->create();
        $managedFarm = $this->farmFor($organization);
        $owner = $this->memberOf($organization, Role::OrgOwner);
        $manager = $this->memberOf($organization, Role::FarmManager);
        $worker = $this->memberOf($organization, Role::Worker);
        $policy = app(UnitOverridePolicy::class);

        $this->assertTrue($policy->canSetFor($owner, $organization, null));
        $this->assertTrue($policy->canSetFor($owner, $organization, $managedFarm->id));
        $this->assertFalse($policy->canSetFor($manager, $organization, null), 'managers cannot change the organization-wide size');
        $this->assertTrue($policy->canSetFor($manager, $organization, $managedFarm->id));
        $this->assertFalse($policy->canSetFor($worker, $organization, $managedFarm->id));
        $this->assertFalse($policy->canSetFor($owner, $organization, $this->farmFor(Organization::factory()->create())->id));
    }

    #[Test]
    #[DataProvider('locales')]
    public function a_farm_manager_sets_their_farms_size_from_the_panel(string $locale): void
    {
        $organization = Organization::factory()->create();
        $farm = $this->farmFor($organization);
        $manager = $this->memberOf($organization, Role::FarmManager, ['locale' => $locale]);
        $this->actingAs($manager);
        app()->setLocale($locale);
        $this->enterPanel($organization);

        Livewire::test(CreateUnitOverride::class)
            ->fillForm(['unit_id' => $this->local->id, 'farm_id' => $farm->id, 'to_base_factor' => '48'])
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertDatabaseHas('unit_overrides', ['farm_id' => $farm->id, 'organization_id' => $organization->id]);

        // Same farm again: rejected with a translated message.
        $component = Livewire::test(CreateUnitOverride::class)
            ->fillForm(['unit_id' => $this->local->id, 'farm_id' => $farm->id, 'to_base_factor' => '49'])
            ->call('create')
            ->assertHasFormErrors(['farm_id']);
        $this->assertSame(trans('messages.unit_override_exists', [], $locale), $component->errors()->first('data.farm_id'));

        // Organization-wide: managers are not allowed.
        $component = Livewire::test(CreateUnitOverride::class)
            ->fillForm(['unit_id' => $this->local->id, 'farm_id' => null, 'to_base_factor' => '49'])
            ->call('create')
            ->assertHasFormErrors(['farm_id']);
        $this->assertSame(trans('messages.unit_override_not_allowed', [], $locale), $component->errors()->first('data.farm_id'));
    }

    #[Test]
    public function workers_cannot_open_the_unit_size_form(): void
    {
        $organization = Organization::factory()->create();
        $worker = $this->memberOf($organization, Role::Worker);

        $this->actingAs($worker)->get("/org/{$organization->slug}/unit-overrides/create")->assertForbidden();
    }

    #[Test]
    public function yemeni_units_are_seeded_and_keep_admin_changes_on_reseed(): void
    {
        $converter = app(UnitConverter::class);
        $this->assertSame('20.25', $converter->toBase(1, 'qasaba_ashari')->baseValue);
        $this->assertSame('29.16', $converter->toBase(1, 'qasaba_hadawi')->baseValue);
        $this->assertSame('100', $converter->convert(1, 'qasaba_ashari', 'dhira2'));
        $this->assertSame('144', $converter->convert(1, 'qasaba_hadawi', 'dhira2'));
        $this->assertSame('0.45', $converter->toBase(1, 'dhira')->baseValue);
        $this->assertSame('44.44', $converter->toBase(1, 'libnah_sanaani')->baseValue);
        $this->assertSame('114.49', $converter->toBase(1, 'libnah_dhamari')->baseValue);
        $this->assertSame('64', $converter->toBase(1, 'libnah_amrani')->baseValue);
        $this->assertSame('56.25', $converter->toBase(1, 'qasaba_ibbi')->baseValue);
        $this->assertSame('100', $converter->convert(1, 'maad', 'libnah_sanaani'));
        $this->assertSame('98', $converter->convert(1, 'maad_tihami', 'libnah_sanaani'));
        $this->assertSame('3600', $converter->toBase(1, 'maad_jizani')->baseValue);

        Unit::query()->where('code', 'qasaba_hadawi')->update(['to_base_factor' => '30']);
        $this->seedReferenceData();
        $this->assertSame('30', (string) (float) Unit::query()->where('code', 'qasaba_hadawi')->value('to_base_factor'));

        foreach (['dhira', 'dhira2', 'libnah_sanaani', 'libnah_dhamari', 'libnah_amrani', 'qasaba_ashari', 'qasaba_hadawi', 'qasaba_ibbi', 'maad', 'maad_tihami', 'maad_jizani'] as $code) {
            $this->assertTrue(Unit::query()->where('code', $code)->value('is_adjustable'), $code);
        }
    }

    private function override(Organization $organization, ?string $farmId, string $size): UnitOverride
    {
        return UnitOverride::query()->create([
            'unit_id' => $this->local->id,
            'organization_id' => $organization->id,
            'farm_id' => $farmId,
            'to_base_factor' => $size,
        ]);
    }

    private function enterPanel(Organization $organization): void
    {
        Filament::setCurrentPanel(Filament::getPanel('org'));
        Filament::setTenant($organization);
        tenancy()->initialize($organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($organization->id);
    }
}

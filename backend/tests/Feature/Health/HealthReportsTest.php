<?php

namespace Tests\Feature\Health;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\Role;
use App\Domains\Billing\Models\Addon;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Health\Enums\DiagnosisConfidence;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\HealthCondition;
use App\Domains\Health\Services\HealthCases;
use App\Domains\Health\Services\HealthReports;
use App\Domains\Inventory\Models\Harvest;
use App\Domains\Tenancy\Models\Membership;
use App\Domains\Tenancy\Models\Organization;
use App\Domains\Tenancy\Services\Members;
use App\Filament\Org\Pages\HealthReports as HealthReportsPage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class HealthReportsTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $owner;

    private User $worker;

    private LandUnit $block;

    /** @var array<string, string> code => condition id */
    private array $conditions = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create(['default_locale' => 'en']);
        $this->farm = $this->farmFor($this->organization);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner, ['name' => 'Owner', 'locale' => 'en']);
        $this->worker = $this->memberOf($this->organization, Role::Supervisor, ['name' => 'Worker']);
        $this->farm->users()->attach($this->worker->id, ['id' => (string) Str::uuid7()]);
        $workerMembership = Membership::query()
            ->where('organization_id', $this->organization->id)
            ->where('user_id', $this->worker->id)
            ->firstOrFail();
        app(Members::class)->savePermissions($workerMembership, [
            Permission::HealthCasesView->value => ['allowed' => false],
            Permission::ReportsView->value => ['allowed' => false],
        ], $this->owner);
        $this->subscribe($this->farm, 'basic', ['agri_doctor']);
        tenancy()->initialize($this->organization);
        $this->block = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'block', 'name' => 'Block A']);
        tenancy()->end();
        foreach (['anthracnose', 'powdery_mildew', 'sigatoka'] as $code) {
            $this->conditions[$code] = HealthCondition::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->value('id');
        }
    }

    private function plant(float $longitude): string
    {
        $crop = Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', 'mango')->value('id');

        return $this->actingAs($this->owner)->postJson("/farms/{$this->farm->id}/plants", ['longitude' => $longitude, 'latitude' => 15.35, 'crop_id' => $crop])
            ->assertCreated()->json('plant.id');
    }

    /** @param list<string> $plantIds */
    private function case(User $by, array $plantIds, string $severity, ?string $condition = null, bool $confirmed = false): HealthCase
    {
        $case = app(HealthCases::class)->open($this->farm, $by, $plantIds === []
            ? ['target' => 'area', 'land_unit_id' => $this->block->id, 'severity' => $severity, 'description' => 'Spots']
            : ['target' => 'plants', 'plant_ids' => $plantIds, 'severity' => $severity, 'description' => 'Spots']);
        if ($condition) {
            tenancy()->initialize($this->organization);
            app(HealthCases::class)->diagnose($case, $this->owner, $this->conditions[$condition], DiagnosisConfidence::High, confirmed: $confirmed);
            tenancy()->end();
        }

        return $case->fresh();
    }

    #[Test]
    public function the_map_health_layer_shows_cases_with_plants_and_severity_colours(): void
    {
        $plants = [$this->plant(44.2), $this->plant(44.2001)];
        $mine = $this->case($this->worker, [$plants[0]], 'severe', 'anthracnose', confirmed: true);
        $this->case($this->owner, [], 'low');

        $layer = $this->actingAs($this->owner)->getJson("/farms/{$this->farm->id}/map/health")->assertOk()->json();
        $this->assertCount(2, $layer['cases']);
        $this->assertSame(['Anthracnose'], array_column($layer['conditions'], 'name'));
        $severe = collect($layer['cases'])->firstWhere('id', $mine->id);
        $this->assertSame([$plants[0]], $severe['plant_ids']);
        $this->assertSame('#dc2626', $severe['color']);
        $this->assertSame($this->conditions['anthracnose'], $severe['condition_id']);
        $area = collect($layer['cases'])->firstWhere('id', '!=', $mine->id);
        $this->assertSame($this->block->id, $area['land_unit_id']);
        $this->assertSame(HealthReports::UNDIAGNOSED, $area['condition_id']);

        // Workers only see the cases they reported.
        $workerLayer = $this->actingAs($this->worker)->getJson("/farms/{$this->farm->id}/map/health")->assertOk()->json();
        $this->assertSame([$mine->id], array_column($workerLayer['cases'], 'id'));
    }

    #[Test]
    public function closed_cases_show_only_when_asked(): void
    {
        $case = $this->case($this->owner, [], 'moderate');
        $case->update(['status' => 'closed', 'closed_at' => now()]);

        $this->actingAs($this->owner)->getJson("/farms/{$this->farm->id}/map/health")->assertOk()->assertJsonCount(0, 'cases');
        $this->actingAs($this->owner)->getJson("/farms/{$this->farm->id}/map/health?closed=1")->assertOk()->assertJsonCount(1, 'cases');
    }

    #[Test]
    public function the_summary_counts_cases_by_condition_severity_and_status(): void
    {
        $plants = [$this->plant(44.2), $this->plant(44.2001), $this->plant(44.2002)];
        $this->case($this->owner, [$plants[0], $plants[1]], 'severe', 'anthracnose', confirmed: true);
        $this->case($this->owner, [$plants[2]], 'low', 'anthracnose');
        $closed = $this->case($this->owner, [], 'moderate', 'powdery_mildew');
        $closed->update(['status' => 'closed', 'closed_at' => $closed->opened_at->addDays(3)]);

        $summary = app(HealthReports::class)->summary($this->organization->id, [$this->farm->id], CarbonImmutable::now()->subMonth(), CarbonImmutable::now());

        $this->assertSame(3, $summary['total']);
        $this->assertSame(2, $summary['open']);
        $this->assertSame(3, $summary['plants']);
        $this->assertEquals(3.0, $summary['days_to_close']);
        $this->assertSame(['Anthracnose', 'Powdery mildew'], array_column($summary['by_condition'], 'name'));
        $this->assertSame([2, 1], array_column($summary['by_condition'], 'cases'));
        $this->assertSame([1, 1, 1, 0], array_column($summary['by_severity'], 'count'));
    }

    #[Test]
    public function the_base_package_follows_two_diseases_at_a_time(): void
    {
        $plant = $this->plant(44.2);
        $this->case($this->owner, [$plant], 'severe', 'anthracnose');
        $reports = app(HealthReports::class);
        $from = CarbonImmutable::now()->subWeeks(3);
        $to = CarbonImmutable::now();

        $spread = $reports->spread($this->farm, [$this->conditions['anthracnose'], $this->conditions['powdery_mildew']], $from, $to);
        $this->assertSame(1, $spread['series'][0]['total_plants']);
        $this->assertSame(1, array_sum($spread['series'][0]['cases']));
        $this->assertSame(0, array_sum($spread['series'][1]['cases']));

        try {
            $reports->spread($this->farm, array_values($this->conditions), $from, $to);
            $this->fail('A third disease should be refused on the base package.');
        } catch (ValidationException $e) {
            $this->assertSame('Your package follows up to 2 diseases at a time.', $e->errors()['conditions'][0]);
        }

        // Advanced analytics lifts the limit.
        $this->farm->subscriptions()->firstOrFail()->addons()->attach(Addon::query()->where('code', 'advanced_analytics')->value('id'), ['id' => (string) Str::uuid7()]);
        app(Entitlements::class)->flush($this->farm);
        $this->assertNull($reports->spreadLimit($this->farm));
        $this->assertCount(3, $reports->spread($this->farm, array_values($this->conditions), $from, $to)['series']);
    }

    #[Test]
    public function compliance_lists_harvests_the_owner_allowed_inside_a_pre_harvest_interval(): void
    {
        tenancy()->initialize($this->organization);
        Harvest::query()->create([
            'organization_id' => $this->organization->id, 'farm_id' => $this->farm->id, 'land_unit_id' => $this->block->id,
            'crop_id' => Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', 'mango')->value('id'),
            'harvested_on' => now()->toDateString(), 'phi_override_reason' => 'Buyer collected early', 'phi_override_by' => $this->owner->id,
        ]);
        tenancy()->end();

        $compliance = app(HealthReports::class)->compliance([$this->farm->id], CarbonImmutable::now()->subMonth(), CarbonImmutable::now());

        $this->assertSame('Buyer collected early', $compliance['phi_overrides'][0]['reason']);
        $this->assertSame('Owner', $compliance['phi_overrides'][0]['by']);
        $this->assertSame('Block A', $compliance['phi_overrides'][0]['place']);
    }

    #[Test]
    public function the_reports_page_follows_diseases_within_the_package_limit(): void
    {
        $plant = $this->plant(44.2);
        $this->case($this->owner, [$plant], 'severe', 'anthracnose');
        $this->actingAs($this->owner);
        Filament::setCurrentPanel(Filament::getPanel('org'));
        Filament::setTenant($this->organization);
        tenancy()->initialize($this->organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);

        Livewire::test(HealthReportsPage::class)
            ->assertSee('Anthracnose')
            ->assertSee(__('web.health_reports.pick_farm_for_spread'))
            ->set('data.farm_id', $this->farm->id)
            ->assertSee(__('web.health_reports.follow_help', ['count' => 2]))
            ->call('toggleCondition', $this->conditions['anthracnose'])
            ->call('toggleCondition', $this->conditions['powdery_mildew'])
            ->call('toggleCondition', $this->conditions['sigatoka'])
            ->assertSet('data.conditions', [$this->conditions['powdery_mildew'], $this->conditions['sigatoka']])
            ->assertSee(__('web.health_reports.spread_chart'));

        $this->actingAs($this->worker);
        $this->get("/org/{$this->organization->slug}/health-reports")->assertForbidden();
    }
}

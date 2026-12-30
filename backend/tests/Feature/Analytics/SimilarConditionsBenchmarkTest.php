<?php

namespace Tests\Feature\Analytics;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\PermissionEffect;
use App\Domains\Access\Enums\Role;
use App\Domains\Access\Models\MembershipPermission;
use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Enums\Measurement;
use App\Domains\Analysis\Enums\SoilTexture;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analytics\Models\AnalyticsReport;
use App\Domains\Analytics\Models\FarmCost;
use App\Domains\Analytics\Notifications\ReportReady;
use App\Domains\Analytics\Services\BenchmarkSettings;
use App\Domains\Analytics\Services\Dashboard\FarmDashboard;
use App\Domains\Analytics\Services\PeerBenchmarks;
use App\Domains\Analytics\Services\SimilarFarms;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Inventory\Enums\MovementType;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\HarvestRecorder;
use App\Domains\Inventory\Services\InventoryLedger;
use App\Domains\Irrigation\Services\WateringRecorder;
use App\Domains\Reports\Reports\HarvestSummaryReport;
use App\Domains\Reports\Reports\YieldReport;
use App\Domains\Reports\Services\ReportContext;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Admin\Pages\SimilarConditionsPage;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Tests the Platform Admin "Similar conditions" settings, cross-organization peer matching,
 * k-anonymity privacy threshold, permission enforcement, and appearance across Advanced Analytics
 * tabs, exports, dashboard, and reports.
 */
class SimilarConditionsBenchmarkTest extends TestCase
{
    private string $mangoId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-10 09:00:00');
        $this->seedReferenceData();
        $this->mangoId = (string) Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', 'mango')->value('id');
    }

    #[Test]
    public function platform_admin_can_configure_similar_conditions_settings(): void
    {
        $admin = User::factory()->platformAdmin()->create(['locale' => 'en']);

        Livewire::actingAs($admin)
            ->test(SimilarConditionsPage::class)
            ->set('data.min_farms', 2)
            ->set('data.match_governorate', true)
            ->set('data.elevation_tolerance_m', 250)
            ->set('data.area_tolerance_pct', 40)
            ->set('data.match_soil_texture', true)
            ->set('data.soil_ph_tolerance', 0.5)
            ->set('data.exclude_same_organization', true)
            ->call('save')
            ->assertNotified();

        $settings = app(BenchmarkSettings::class);
        $settings->flush();
        $all = $settings->all();

        $this->assertSame(2, $all['min_farms']);
        $this->assertTrue($all['match_governorate']);
        $this->assertSame(250, $all['elevation_tolerance_m']);
        $this->assertSame(40, $all['area_tolerance_pct']);
        $this->assertTrue($all['match_soil_texture']);
        $this->assertSame(0.5, $all['soil_ph_tolerance']);
        $this->assertTrue($all['exclude_same_organization']);
    }

    #[Test]
    public function similar_farms_filters_peers_across_orgs_and_respects_k_anonymity(): void
    {
        app(BenchmarkSettings::class)->save([
            'enabled' => true,
            'min_farms' => 2,
            'exclude_same_organization' => true,
            'match_governorate' => true,
            'elevation_tolerance_m' => 200,
            'match_crop' => true,
            'match_soil_texture' => true,
            'missing_data_policy' => BenchmarkSettings::MISSING_EXCLUDE,
        ]);

        // Target farm: Ibb, 1500m, Loam, Mango, YER
        [$orgA, $farmA, $ownerA] = $this->makeSeededFarm('Target Org', 'Target Farm', 'Ibb', 1500, 1000, 100000, SoilTexture::Loam, advanced: true);

        // Only 1 matching peer so far => insufficient (< min_farms = 2)
        $this->makeSeededFarm('Peer Org 1', 'Secret Peer 1', 'Ibb', 1600, 1400, 140000, SoilTexture::Loam);

        // Non-matching peers: wrong governorate, wrong elevation, wrong soil texture
        $this->makeSeededFarm('Other Gov Org', 'Aden Farm', 'Aden', 1500, 2000, 200000, SoilTexture::Loam);
        $this->makeSeededFarm('High Elev Org', 'Mountain Farm', 'Ibb', 2500, 2000, 200000, SoilTexture::Loam);
        $this->makeSeededFarm('Sandy Org', 'Sandy Farm', 'Ibb', 1500, 2000, 200000, SoilTexture::Sand);

        // Same-org farm should be excluded because exclude_same_organization = true
        $sameOrgFarm = $this->addFarmToOrg($orgA, 'Sibling Farm', 'Ibb', 1500, 1800, 180000, SoilTexture::Loam);

        $matches1 = app(SimilarFarms::class)->matching($farmA, $this->mangoId, 2026);
        $this->assertCount(1, $matches1);
        $this->assertNotContains($sameOrgFarm->id, $matches1->pluck('id')->all());

        tenancy()->initialize($orgA);
        $benchInsufficient = app(PeerBenchmarks::class)->forYield($farmA, $this->mangoId, 2026, 'ha', 1000.0);
        tenancy()->end();
        $this->assertSame('insufficient', $benchInsufficient['status']);
        $this->assertSame(1, $benchInsufficient['peer_farms']);
        $this->assertSame([], $benchInsufficient['metrics']);

        // Add 2nd matching peer in a different org (1600 kg/ha) => peer avg = (1400 + 1600) / 2 = 1500 kg/ha
        $this->makeSeededFarm('Peer Org 2', 'Secret Peer 2', 'Ibb', 1400, 1600, 160000, SoilTexture::Loam);
        app(SimilarFarms::class)->flush();

        // Check Yield tab, Costs tab, Compare tab, Exports, Dashboard, and Yield Report!
        $yieldResponse = $this->actingAs($ownerA)->get("/farms/{$farmA->id}/analytics/yield");
        $yieldResponse->assertOk();
        $yieldProps = $yieldResponse->viewData('page')['props']['data'];
        $this->assertSame('ready', $yieldProps['benchmark']['status']);
        $this->assertSame(2, $yieldProps['benchmark']['peer_farms']);
        $kgHa = collect($yieldProps['benchmark']['metrics'])->firstWhere('key', 'kg_ha');
        $this->assertEquals(1500.0, $kgHa['peer_avg']);
        $this->assertEquals(1000.0, $kgHa['yours']);
        // Never leak peer farm or org names!
        $yieldResponse->assertDontSee('Secret Peer 1');
        $yieldResponse->assertDontSee('Peer Org 1');

        // Costs tab
        $costsResponse = $this->actingAs($ownerA)->get("/farms/{$farmA->id}/analytics/costs");
        $costsResponse->assertOk();
        $costsProps = $costsResponse->viewData('page')['props']['data'];
        $this->assertSame('ready', $costsProps['benchmark']['status']);
        $this->assertNotEmpty($costsProps['benchmark']['metrics']);

        // Compare tab shows anonymous similar-farms row even with 1 advanced farm in org
        $compareResponse = $this->actingAs($ownerA)->get("/farms/{$farmA->id}/analytics/compare");
        $compareResponse->assertOk();
        $compareProps = $compareResponse->viewData('page')['props']['data'];
        $this->assertSame('ready', $compareProps['benchmark']['status']);
        $this->assertEquals(1500.0, $compareProps['benchmark']['row']['kg_ha']);

        // Excel & PDF exports contain the benchmark summary notes
        $xlsx = $this->actingAs($ownerA)->get("/farms/{$farmA->id}/analytics/yield/export?format=xlsx");
        $xlsx->assertOk();
        $tmp = tempnam(sys_get_temp_dir(), 'bench');
        file_put_contents($tmp, $xlsx->getContent());
        $reader = new Reader;
        $reader->open($tmp);
        $text = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $text[] = implode(' ', array_map(fn ($c) => (string) $c->getValue(), $row->getCells()));
            }
        }
        $reader->close();
        unlink($tmp);
        $joined = implode("\n", $text);
        $this->assertStringContainsString('1500', $joined);
        $this->assertStringNotContainsString('Secret Peer 1', $joined);

        $pdf = $this->actingAs($ownerA)->get("/farms/{$farmA->id}/analytics/yield/export?format=pdf");
        $pdf->assertOk();

        // Dashboard includes similar-conditions benchmark summary
        $dashboard = app(FarmDashboard::class)->for($ownerA, $orgA, Farm::query()->whereKey($farmA->id)->get());
        $this->assertSame('ready', $dashboard['benchmark']['status']);
        $this->assertSame(2, $dashboard['benchmark']['peer_farms']);

        // YieldReport & HarvestSummaryReport include similar_farms per crop
        tenancy()->initialize($orgA);
        $yieldReport = YieldReport::compute($farmA, ['from' => '2026-01-01', 'to' => '2026-12-31'], true);
        $this->assertEquals(1500.0, $yieldReport['crops'][0]['similar_farms']['kg_per_ha']);
        $summaryReport = app(HarvestSummaryReport::class)->run(new ReportContext($orgA, $farmA, $ownerA, ['from' => '2026-01-01', 'to' => '2026-12-31'], 'en'));
        $this->assertEquals(1500.0, $summaryReport['similar_farms'][$this->mangoId]['kg_per_ha']);

        // Scheduled ReportReady mail attaches PDF with benchmarks cleanly
        $saved = AnalyticsReport::query()->create([
            'farm_id' => $farmA->id,
            'name' => 'Weekly Mango',
            'group_by' => 'season',
            'measures' => ['kg_ha', 'cost_kg'],
            'filters' => ['crop_id' => $this->mangoId],
            'schedule' => 'weekly',
            'recipients' => [$ownerA->id],
            'created_by' => $ownerA->id,
        ]);
        tenancy()->end();
        $mail = (new ReportReady($saved->id))->toMail($ownerA);
        $this->assertCount(1, $mail->rawAttachments);
    }

    #[Test]
    public function benchmarks_are_hidden_without_advanced_addon_and_respect_permissions(): void
    {
        app(BenchmarkSettings::class)->save(['enabled' => true, 'min_farms' => 1, 'match_crop' => true]);

        [$orgBase, $farmBase, $ownerBase] = $this->makeSeededFarm('Base Org', 'Base Farm', 'Ibb', 1500, 1000, 100000, SoilTexture::Loam, advanced: false);
        $this->makeSeededFarm('Peer Org', 'Peer Farm', 'Ibb', 1500, 1500, 150000, SoilTexture::Loam);

        // Base package farm: no peer benchmark on dashboard or YieldReport
        $dashboard = app(FarmDashboard::class)->for($ownerBase, $orgBase, Farm::query()->whereKey($farmBase->id)->get());
        $this->assertNull($dashboard['benchmark']);
        tenancy()->initialize($orgBase);
        $yieldReport = YieldReport::compute($farmBase, ['from' => '2026-01-01', 'to' => '2026-12-31'], false);
        tenancy()->end();
        $this->assertNull($yieldReport['crops'][0]['similar_farms']);

        // Advanced farm with a manager stripped of CostsView must NOT receive peer cost_per_kg on dashboard
        [$orgAdv, $farmAdv] = $this->makeSeededFarm('Adv Org', 'Adv Farm', 'Ibb', 1500, 1000, 100000, SoilTexture::Loam, advanced: true);
        $manager = $this->memberOf($orgAdv, Role::FarmManager);
        $farmAdv->users()->attach($manager->id, ['id' => (string) Str::uuid7()]);
        $membership = $orgAdv->memberships()->where('user_id', $manager->id)->firstOrFail();
        MembershipPermission::query()->create([
            'membership_id' => $membership->id,
            'organization_id' => $orgAdv->id,
            'user_id' => $manager->id,
            'permission' => Permission::CostsView,
            'effect' => PermissionEffect::Removed,
        ]);

        $managerDash = app(FarmDashboard::class)->for($manager, $orgAdv, Farm::query()->whereKey($farmAdv->id)->get());
        $keys = array_column($managerDash['benchmark']['metrics'] ?? [], 'key');
        $this->assertContains('kg_ha', $keys);
        $this->assertNotContains('cost_per_kg', $keys);
    }

    /** @return array{0: Organization, 1: Farm, 2: User} */
    private function makeSeededFarm(string $orgName, string $farmName, string $governorate, float $elevation, float $kg, float $cost, SoilTexture $texture, bool $advanced = false): array
    {
        $org = Organization::factory()->create(['name' => $orgName, 'currency' => 'YER', 'default_locale' => 'en']);
        $owner = $this->memberOf($org, Role::OrgOwner, ['locale' => 'en']);
        $farm = $this->addFarmToOrg($org, $farmName, $governorate, $elevation, $kg, $cost, $texture, $advanced);

        return [$org, $farm, $owner];
    }

    private function addFarmToOrg(Organization $org, string $farmName, string $governorate, float $elevation, float $kg, float $cost, SoilTexture $texture, bool $advanced = false): Farm
    {
        $farm = $this->farmFor($org, [
            'name' => $farmName,
            'governorate' => $governorate,
            'elevation_m' => $elevation,
            'area_m2' => 10000,
            'timezone' => 'Asia/Aden',
        ]);

        if ($advanced) {
            $this->subscribe($farm, 'basic', ['advanced_analytics']);
        }

        tenancy()->initialize($org);
        $block = LandUnit::query()->create(['farm_id' => $farm->id, 'type' => 'block', 'name' => 'Block 1']);
        DB::statement('UPDATE land_units SET area_m2 = 10000 WHERE id = ?', [$block->id]);
        for ($i = 1; $i <= 10; $i++) {
            Plant::query()->create(['farm_id' => $farm->id, 'land_unit_id' => $block->id, 'crop_id' => $this->mangoId, 'row_no' => 1, 'position_no' => $i]);
        }
        $store = Warehouse::query()->create(['name' => 'Main Store', 'farm_id' => $farm->id]);
        $fert = InventoryItem::query()->create(['type' => 'fertilizer', 'name' => 'Urea', 'dimension' => 'mass', 'default_unit' => 'kg']);
        app(InventoryLedger::class)->record($store, $fert, MovementType::Purchase, ['quantity' => 500, 'unit' => 'kg', 'total_cost' => 100000, 'occurred_at' => '2026-01-10']);

        app(HarvestRecorder::class)->record($farm, [
            'land_unit_id' => $block->id,
            'crop_id' => $this->mangoId,
            'harvested_on' => '2026-06-15',
            'lots' => [['quantity' => $kg, 'unit' => 'kg', 'warehouse_id' => $store->id]],
        ]);
        FarmCost::query()->create([
            'farm_id' => $farm->id,
            'land_unit_id' => $block->id,
            'category' => 'labour',
            'amount' => $cost,
            'currency' => 'YER',
            'spent_on' => '2026-05-01',
        ]);
        app(WateringRecorder::class)->record($farm, [
            'land_unit_id' => $block->id,
            'method' => 'drip',
            'watered_on' => '2026-05-15',
            'litres' => 500000,
        ]);
        $test = LabTest::query()->create([
            'farm_id' => $farm->id,
            'land_unit_id' => $block->id,
            'kind' => AnalysisKind::Soil,
            'sampled_on' => '2026-02-01',
            'texture' => $texture,
        ]);
        $test->results()->create(['measurement' => Measurement::Ph, 'value' => 7.0]);
        tenancy()->end();

        return $farm->fresh();
    }
}

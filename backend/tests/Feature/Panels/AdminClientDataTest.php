<?php

namespace Tests\Feature\Panels;

use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Enums\Measurement;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Equipment\Models\Equipment;
use App\Domains\Equipment\Models\EquipmentType;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Health\Enums\AffectedPart;
use App\Domains\Health\Enums\CaseSeverity;
use App\Domains\Health\Enums\ConditionType;
use App\Domains\Health\Enums\DiagnosisConfidence;
use App\Domains\Health\Enums\TreatmentKind;
use App\Domains\Health\Models\HealthCondition;
use App\Domains\Health\Models\Symptom;
use App\Domains\Health\Services\HealthCases;
use App\Domains\Health\Services\Prescriptions;
use App\Domains\Inventory\Enums\ItemType;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Reference\Enums\Dimension;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Admin\Resources\ClientEquipmentResource;
use App\Filament\Admin\Resources\ClientHealthCaseResource;
use App\Filament\Admin\Resources\ClientHealthConditionResource;
use App\Filament\Admin\Resources\ClientInventoryResource;
use App\Filament\Admin\Resources\ClientLabTestResource;
use App\Filament\Admin\Resources\ClientRecordResource;
use App\Filament\Admin\Resources\ClientSymptomResource;
use App\Filament\Admin\Resources\ClientTaskResource;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Platform admin can read-only inspect every organization's symptoms, diseases/treatments, cases/prescriptions, tasks, lab tests, stock, equipment, and plans. */
class AdminClientDataTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
    }

    /** @return array<string, array{0: string}> */
    public static function locales(): array
    {
        return ['Arabic' => ['ar'], 'English' => ['en']];
    }

    #[Test]
    #[DataProvider('locales')]
    public function platform_admin_can_view_all_org_data_read_only(string $locale): void
    {
        $admin = User::factory()->platformAdmin()->create(['locale' => $locale]);
        $org = Organization::factory()->create(['name' => 'مزرعة الوادي']);
        $farm = $this->farmFor($org, ['name' => 'حقل الوادي']);
        $cropId = Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', 'mango')->value('id');

        tenancy()->initialize($org);

        $symptom = Symptom::query()->create([
            'code' => 'org_spot_1',
            'name' => ['ar' => 'تبقع خاص بالمزرعة', 'en' => 'Org custom spot'],
            'affected_part' => AffectedPart::Leaf,
        ]);

        $condition = HealthCondition::query()->create([
            'code' => 'org_blight_1',
            'name' => ['ar' => 'لفحة خاصة', 'en' => 'Org custom blight'],
            'type' => ConditionType::Fungal,
        ]);
        $condition->treatments()->create([
            'name' => ['ar' => 'رش نحاسي', 'en' => 'Copper spray'],
            'kind' => TreatmentKind::Chemical,
        ]);

        $unit = LandUnit::query()->create([
            'farm_id' => $farm->id,
            'type' => 'block',
            'name' => 'Block A',
        ]);
        $case = app(HealthCases::class)->open($farm, $admin, [
            'target' => 'area',
            'land_unit_id' => $unit->id,
            'severity' => CaseSeverity::Moderate->value,
            'description' => 'Leaves curling in block A',
        ]);
        app(HealthCases::class)->diagnose($case, $admin, $condition->rootId(), DiagnosisConfidence::Medium);
        $rx = app(Prescriptions::class)->draft($case, $admin);
        $rx->lines()->create(['name' => 'Copper oxychloride']);

        $task = Task::query()->create([
            'farm_id' => $farm->id,
            'title' => 'Inspect block A',
            'due_on' => now()->addDays(2)->toDateString(),
        ]);

        $labTest = LabTest::query()->create([
            'farm_id' => $farm->id,
            'kind' => AnalysisKind::Soil,
            'crop_id' => $cropId,
            'sampled_on' => now()->toDateString(),
            'lab_name' => 'Sanaa Soil Lab',
        ]);
        $labTest->results()->create([
            'measurement' => Measurement::Ph,
            'value' => 7.2,
        ]);

        $item = InventoryItem::query()->create([
            'type' => ItemType::Fertilizer,
            'name' => 'NPK 20-20-20',
            'dimension' => Dimension::Mass,
            'default_unit' => 'kg',
        ]);

        $equipmentType = EquipmentType::query()->withoutGlobalScopes()->first()
            ?? EquipmentType::query()->create(['code' => 'tractor_t', 'name' => ['ar' => 'جرار', 'en' => 'Tractor']]);
        $equipment = Equipment::query()->create([
            'farm_id' => $farm->id,
            'equipment_type_id' => $equipmentType->id,
            'name' => 'Tractor 1',
        ]);

        tenancy()->end();

        // All client data resources are strictly read-only.
        foreach ([
            ClientRecordResource::class,
            ClientSymptomResource::class,
            ClientHealthConditionResource::class,
            ClientHealthCaseResource::class,
            ClientTaskResource::class,
            ClientLabTestResource::class,
            ClientInventoryResource::class,
            ClientEquipmentResource::class,
        ] as $resource) {
            $this->assertFalse($resource::canCreate(), "{$resource} must not allow create");
        }
        $this->assertFalse(ClientSymptomResource::canEdit($symptom));
        $this->assertFalse(ClientSymptomResource::canDelete($symptom));
        $this->assertFalse(ClientHealthConditionResource::canEdit($condition));
        $this->assertFalse(ClientHealthCaseResource::canEdit($case));
        $this->assertFalse(ClientTaskResource::canEdit($task));
        $this->assertFalse(ClientLabTestResource::canEdit($labTest));
        $this->assertFalse(ClientInventoryResource::canEdit($item));
        $this->assertFalse(ClientEquipmentResource::canEdit($equipment));

        $urls = [
            "/admin/organizations/{$org->id}",
            '/admin/client-symptoms',
            "/admin/client-symptoms/{$symptom->id}",
            '/admin/client-health-conditions',
            "/admin/client-health-conditions/{$condition->id}",
            '/admin/client-health-cases',
            "/admin/client-health-cases/{$case->id}",
            '/admin/client-tasks',
            "/admin/client-tasks/{$task->id}",
            '/admin/client-lab-tests',
            "/admin/client-lab-tests/{$labTest->id}",
            '/admin/client-inventory',
            "/admin/client-inventory/{$item->id}",
            '/admin/client-equipment',
            "/admin/client-equipment/{$equipment->id}",
            '/admin/similar-conditions',
        ];

        foreach ($urls as $url) {
            $response = $this->actingAs($admin)->get($url);
            $response->assertOk();
            $visibleText = strip_tags($response->getContent());
            $this->assertDoesNotMatchRegularExpression('/\b(?:benchmarks|fields|sections|resources|actions)\.[a-z0-9_.]+\b/', $visibleText, "Raw translation key leaked on {$url} ({$locale})");
        }

        // Verify the org's custom items appear on their dedicated read-only views.
        $this->actingAs($admin)->get("/admin/client-health-conditions/{$condition->id}")
            ->assertSee($locale === 'ar' ? 'رش نحاسي' : 'Copper spray');
        $this->actingAs($admin)->get("/admin/client-health-cases/{$case->id}")
            ->assertSee('Copper oxychloride');
        $this->actingAs($admin)->get("/admin/client-lab-tests/{$labTest->id}")
            ->assertSee('Sanaa Soil Lab');
    }
}

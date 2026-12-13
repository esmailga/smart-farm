<?php

namespace Tests\Feature\Reports;

use App\Domains\Farms\Models\Season;
use App\Domains\Reports\Exceptions\ReportNotAvailableException;
use App\Domains\Reports\Services\ReportRegistry;
use App\Domains\Reports\Services\ReportRunner;
use App\Domains\Tenancy\Models\Organization;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReportEngineTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
    }

    #[Test]
    public function reports_require_the_feature_in_the_farms_package(): void
    {
        $farm = $this->farmFor(Organization::factory()->create());

        $this->expectException(ReportNotAvailableException::class);

        app(ReportRunner::class)->run('farm.overview', $farm);
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_not_in_package_message_is_translated(string $locale): void
    {
        app()->setLocale($locale);
        $farm = $this->farmFor(Organization::factory()->create());

        try {
            app(ReportRunner::class)->run('farm.overview', $farm);
            $this->fail('Expected exception');
        } catch (ReportNotAvailableException $e) {
            $this->assertSame(trans('reports.errors.not_in_package', [], $locale), $e->getMessage());
        }
    }

    #[Test]
    public function a_report_run_is_recorded_with_its_result(): void
    {
        $organization = Organization::factory()->create();
        $farm = $this->farmFor($organization);
        $this->subscribe($farm);
        Season::query()->create(['organization_id' => $organization->id, 'farm_id' => $farm->id, 'name' => 'Spring', 'starts_on' => '2026-03-01', 'ends_on' => '2026-05-31']);
        Season::query()->create(['organization_id' => $organization->id, 'name' => 'Old', 'starts_on' => '2024-03-01', 'ends_on' => '2024-05-31']);

        $run = app(ReportRunner::class)->run('farm.overview', $farm, ['from' => '2026-01-01']);

        $this->assertSame('completed', $run->status);
        $this->assertSame($farm->id, $run->result['farm']['id']);
        $this->assertSame(['Spring'], array_column($run->result['seasons'], 'name'));
        $this->assertDatabaseHas('report_runs', ['id' => $run->id, 'report_key' => 'farm.overview', 'organization_id' => $organization->id]);
    }

    #[Test]
    public function report_parameters_are_validated(): void
    {
        $farm = $this->farmFor(Organization::factory()->create());
        $this->subscribe($farm);

        $this->expectException(ValidationException::class);

        app(ReportRunner::class)->run('farm.overview', $farm, ['from' => '2026-05-01', 'to' => '2026-01-01']);
    }

    #[Test]
    public function every_report_title_is_translated(): void
    {
        foreach (app(ReportRegistry::class)->all() as $key => $class) {
            foreach (['ar', 'en'] as $locale) {
                $this->assertTrue(trans()->hasForLocale("reports.{$key}.title", $locale), "{$locale}: reports.{$key}.title");
                $this->assertTrue(trans()->hasForLocale("reports.{$key}.description", $locale), "{$locale}: reports.{$key}.description");
            }
        }
    }

    #[Test]
    public function the_analytics_date_dimension_is_populated(): void
    {
        $row = DB::selectOne("SELECT * FROM analytics.dim_date WHERE date = '2026-12-13'");

        $this->assertSame(20261213, (int) $row->date_key);
        $this->assertSame(7, (int) $row->day_of_week); // Sunday
        $this->assertGreaterThan(20000, DB::table('analytics.dim_date')->count());
    }
}

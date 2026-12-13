<?php

namespace Tests\Feature\Tenancy;

use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Exceptions\MissingOrganizationException;
use App\Domains\Tenancy\Models\Organization;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TenancyIsolationTest extends TestCase
{
    #[Test]
    public function queries_only_see_the_current_organizations_records(): void
    {
        $a = Organization::factory()->create();
        $b = Organization::factory()->create();
        $farmA = $this->farmFor($a);
        $this->farmFor($b);

        tenancy()->initialize($a);

        $this->assertSame([$farmA->id], Farm::query()->pluck('id')->all());
        $this->assertNull(Farm::query()->whereKey(Farm::query()->withoutGlobalScopes()->where('organization_id', $b->id)->value('id'))->first());
    }

    #[Test]
    public function new_records_are_stamped_with_the_current_organization(): void
    {
        $organization = Organization::factory()->create();
        tenancy()->initialize($organization);

        $farm = Farm::query()->create(['name' => 'North field']);

        $this->assertSame($organization->id, $farm->organization_id);
    }

    #[Test]
    public function records_cannot_be_created_without_an_organization(): void
    {
        $this->expectException(MissingOrganizationException::class);

        Farm::query()->create(['name' => 'Orphan']);
    }

    #[Test]
    public function records_cannot_move_to_another_organization(): void
    {
        $farm = $this->farmFor(Organization::factory()->create());

        $this->expectException(MissingOrganizationException::class);

        $farm->update(['organization_id' => Organization::factory()->create()->id]);
    }

    #[Test]
    public function organizations_use_uuid_v7_ids_and_real_columns(): void
    {
        $organization = Organization::factory()->create(['name' => 'Test']);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-/', $organization->id);
        $this->assertDatabaseHas('organizations', ['id' => $organization->id, 'name' => 'Test']);
    }
}

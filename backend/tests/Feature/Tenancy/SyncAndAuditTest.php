<?php

namespace Tests\Feature\Tenancy;

use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Season;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class SyncAndAuditTest extends TestCase
{
    #[Test]
    public function every_write_gets_a_higher_sync_version(): void
    {
        $farm = $this->farmFor(Organization::factory()->create());
        $created = $farm->sync_version;

        $farm->update(['name' => 'Renamed']);
        $updated = $farm->fresh()->sync_version;

        $farm->delete();
        $deleted = Farm::query()->withoutGlobalScopes()->withTrashed()->find($farm->id)->sync_version;

        $this->assertGreaterThan(0, $created);
        $this->assertGreaterThan($created, $updated);
        $this->assertGreaterThan($updated, $deleted);
    }

    #[Test]
    public function changes_are_logged_with_organization_and_farm(): void
    {
        $organization = Organization::factory()->create();
        $user = User::factory()->create();
        $this->actingAs($user);
        tenancy()->initialize($organization);

        $farm = Farm::query()->create(['name' => 'Wadi farm']);
        $farm->update(['name' => 'Wadi farm 2']);

        $log = Activity::query()->where('subject_id', $farm->id)->where('event', 'updated')->firstOrFail();
        $this->assertSame($organization->id, $log->organization_id);
        $this->assertSame($farm->id, $log->farm_id);
        $this->assertSame($user->id, $log->causer_id);
        $this->assertSame('Wadi farm', $log->properties['old']['name']);
        $this->assertSame('Wadi farm 2', $log->properties['attributes']['name']);
        $this->assertArrayNotHasKey('sync_version', $log->properties['attributes']);
    }

    #[Test]
    public function passwords_never_reach_the_activity_log(): void
    {
        $user = User::factory()->create();
        $user->update(['password' => 'a-new-secret-password']);

        foreach (Activity::query()->where('subject_id', $user->id)->get() as $log) {
            $this->assertArrayNotHasKey('password', $log->properties['attributes'] ?? []);
        }
    }

    #[Test]
    public function sign_ins_are_logged(): void
    {
        $user = User::factory()->create(['email' => 'log@example.test']);

        $this->post('/login', ['email' => 'log@example.test', 'password' => 'password']);
        $this->post('/logout');
        $this->post('/login', ['email' => 'log@example.test', 'password' => 'wrong']);

        $this->assertTrue(Activity::query()->where('event', 'login')->where('causer_id', $user->id)->exists());
        $this->assertTrue(Activity::query()->where('event', 'logout')->where('causer_id', $user->id)->exists());
        $this->assertTrue(Activity::query()->where('event', 'login_failed')->exists());
        $this->assertNotNull($user->fresh()->last_login_at);
    }

    #[Test]
    public function farm_specific_seasons_win_over_organization_wide_ones(): void
    {
        $organization = Organization::factory()->create();
        $farm = $this->farmFor($organization);
        Season::query()->create(['organization_id' => $organization->id, 'name' => 'Org 2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        Season::query()->create(['organization_id' => $organization->id, 'farm_id' => $farm->id, 'name' => 'Farm summer', 'starts_on' => '2026-06-01', 'ends_on' => '2026-09-30']);

        $this->assertSame('Farm summer', Season::forFarmOn($farm, new \DateTimeImmutable('2026-07-15'))->name);
        $this->assertSame('Org 2026', Season::forFarmOn($farm, new \DateTimeImmutable('2026-02-01'))->name);
        $this->assertNull(Season::forFarmOn($farm, new \DateTimeImmutable('2027-02-01')));
    }

    #[Test]
    public function a_season_cannot_end_before_it_starts(): void
    {
        $organization = Organization::factory()->create();

        $this->expectException(QueryException::class);

        Season::query()->create(['organization_id' => $organization->id, 'name' => 'Bad', 'starts_on' => '2026-05-01', 'ends_on' => '2026-04-01']);
    }
}

<?php

namespace Tests\Feature\Tenancy;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\Role;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tasks\Enums\TaskKind;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/** Pages read each fact about a person's access once, and never act on one that has since changed. */
class AccessMemoryTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->organization = Organization::factory()->create();
        $this->farm = $this->farmFor($this->organization);
        $this->worker = $this->memberOf($this->organization, Role::Worker);
        $this->farm->users()->attach($this->worker->id, ['id' => (string) Str::uuid7()]);
    }

    private function access(): AccessManager
    {
        return app(AccessManager::class);
    }

    private function mayWork(): bool
    {
        return $this->access()->canOnFarm($this->worker, $this->farm, Permission::TasksExecute);
    }

    private function queries(callable $do): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $do();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    #[Test]
    public function asking_again_reads_nothing_from_the_database(): void
    {
        $this->assertTrue($this->mayWork());

        $this->assertSame(0, $this->queries(function (): void {
            $this->assertTrue($this->mayWork());
            $this->assertFalse($this->access()->canOnFarm($this->worker, $this->farm, Permission::TasksManage));
            // Another copy of the same person, as lists load them.
            $this->assertTrue($this->access()->canAccessFarm((new User)->forceFill($this->worker->getAttributes()), $this->farm));
        }));
    }

    #[Test]
    public function taking_access_away_counts_at_once(): void
    {
        $this->assertTrue($this->mayWork());
        DB::table('farm_user')->where('user_id', $this->worker->id)->delete();
        $this->assertFalse($this->mayWork());

        $this->farm->users()->attach($this->worker->id, ['id' => (string) Str::uuid7()]);
        $this->assertTrue($this->mayWork());
        $this->access()->inOrganization($this->organization, fn () => $this->worker->syncRoles([Role::Viewer->value]), $this->worker);
        $this->assertFalse($this->mayWork());

        $this->access()->inOrganization($this->organization, fn () => $this->worker->syncRoles([Role::Worker->value]), $this->worker);
        $this->assertTrue($this->mayWork());
        DB::table('organization_user')->where('user_id', $this->worker->id)->update(['status' => 'suspended']);
        $this->assertFalse($this->mayWork());
    }

    #[Test]
    public function access_given_in_a_transaction_that_is_undone_does_not_stay(): void
    {
        $other = $this->farmFor($this->organization);
        try {
            DB::transaction(function () use ($other): void {
                $other->users()->attach($this->worker->id, ['id' => (string) Str::uuid7()]);
                $this->assertTrue($this->access()->canAccessFarm($this->worker, $other));
                throw new RuntimeException('undo');
            });
        } catch (RuntimeException) {
        }

        $this->assertFalse($this->access()->canAccessFarm($this->worker, $other));
    }

    #[Test]
    public function the_next_request_starts_afresh(): void
    {
        $supervisor = $this->memberOf($this->organization, Role::Supervisor);
        $this->farm->users()->attach($supervisor->id, ['id' => (string) Str::uuid7()]);
        $this->travelTo(now());
        DB::table('organization_user')->where('user_id', $supervisor->id)->update(['expires_at' => now()->addHour()]);
        $this->actingAs($supervisor)->get("/farms/{$this->farm->id}/map")->assertOk();

        // Nothing is written when a membership runs out, so only the new request can notice it.
        $this->travel(2)->hours();
        $this->actingAs($supervisor)->get("/farms/{$this->farm->id}/map")->assertForbidden();
    }

    #[Test]
    public function more_tasks_and_farms_do_not_mean_many_more_queries(): void
    {
        $owner = $this->memberOf($this->organization, Role::OrgOwner);
        $task = fn (Farm $farm) => $this->organization->run(fn () => Task::query()->create([
            'farm_id' => $farm->id, 'title' => 'Prune', 'kind' => TaskKind::General, 'due_on' => now()->toDateString(), 'created_by' => $owner->id,
        ]));
        $task($this->farm);
        foreach (['/dashboard', "/farms/{$this->farm->id}/map", "/org/{$this->organization->slug}/tasks"] as $url) {
            $this->actingAs($owner)->get($url)->assertOk();
            $before[$url] = $this->queries(fn () => $this->actingAs($owner)->get($url)->assertOk());
        }
        foreach (range(1, 30) as $i) {
            $task($this->farm);
        }
        foreach ($before as $url => $queries) {
            $this->assertLessThan(120, $queries, $url);
            $this->assertLessThanOrEqual($queries + 5, $this->queries(fn () => $this->actingAs($owner)->get($url)->assertOk()), "{$url} asks the database again for every task");
        }
    }
}

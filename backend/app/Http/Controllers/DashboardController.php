<?php

namespace App\Http\Controllers;

use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Http\Controllers\Farms\TaskController;
use App\Http\Presenters\FarmNavigation;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\PermissionRegistrar;

/** The first page after signing in: the person's open tasks, their farms, and their organizations' panels. */
class DashboardController extends Controller
{
    /** Tasks shown here; the rest are on the farms' maps. */
    private const TASKS = 20;

    public function __invoke(Request $request, FarmNavigation $navigation): Response
    {
        /** @var User $user */
        $user = $request->user();
        $organizations = $user->usableOrganizations()->orderBy('name')->get();
        $farms = Farm::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->whereIn('organization_id', $organizations->modelKeys())->orderBy('name')->get()
            ->filter(fn (Farm $farm) => Gate::forUser($user)->allows('view', $farm));
        $links = $farms->mapWithKeys(fn (Farm $farm) => [$farm->id => $navigation->links($user, $farm)])->all();
        $tasks = $this->tasks($user, $organizations, $farms, $links);

        return Inertia::render('Dashboard', [
            'tasks' => array_slice($tasks, 0, self::TASKS),
            'more_tasks' => max(0, count($tasks) - self::TASKS),
            'farms' => $farms->values()->map(fn (Farm $farm) => ['id' => $farm->id, 'name' => $farm->name, 'links' => $links[$farm->id]]),
            'organizations' => $organizations->map(fn (Organization $o) => [
                'id' => $o->id,
                'name' => $o->name,
                'url' => url('/org/'.$o->slug),
            ]),
        ]);
    }

    /**
     * Open tasks on the person's farms: their own, and for those who manage tasks also anyone's
     * that are due. The most urgent come first.
     *
     * @param  Collection<int, Organization>  $organizations
     * @param  Collection<int, Farm>  $farms
     * @param  array<string, list<array{key: string, area: string, url: string}>>  $links
     * @return list<array<string, mixed>>
     */
    private function tasks(User $user, Collection $organizations, Collection $farms, array $links): array
    {
        $tasks = [];
        foreach ($organizations as $organization) {
            $organization->run(function () use ($organization, $farms, $user, $links, &$tasks): void {
                app(PermissionRegistrar::class)->setPermissionsTeamId($organization->getKey());
                foreach ($farms->where('organization_id', $organization->id) as $farm) {
                    $map = collect($links[$farm->id])->firstWhere('key', 'map')['url'] ?? null;
                    $today = now($farm->timezone ?: config('app.timezone'))->toDateString();
                    foreach (TaskController::forMap($farm, $user) as $task) {
                        $due = $task['due_on'] !== null && $task['due_on'] <= $today;
                        if ($task['status'] === 'open' && ($task['my_part'] === 'open' || ($task['my_part'] === null && $due))) {
                            $tasks[] = [...$task, 'farm' => $farm->name,
                                'map_url' => $map ? $map.'?task='.$task['id'] : null,
                                'complete_url' => route('farms.tasks.complete', [$farm, $task['id']])];
                        }
                    }
                }
            });
        }
        usort($tasks, fn (array $a, array $b) => ($a['due_on'] ?? '9999') <=> ($b['due_on'] ?? '9999'));

        return $tasks;
    }
}

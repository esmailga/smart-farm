<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class FarmController extends Controller
{
    /** Every farm the user can open, grouped by organization. */
    public function index(Request $request, AccessManager $access): Response
    {
        /** @var User $user */
        $user = $request->user();

        $organizations = $user->is_platform_admin
            ? Organization::query()->orderBy('name')->get()
            : $user->usableOrganizations()->orderBy('name')->get();

        $farms = Farm::query()->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('organization_id', $organizations->modelKeys())
            ->orderBy('name')
            ->get()
            ->filter(fn (Farm $farm) => Gate::forUser($user)->allows('view', $farm));

        $counts = DB::table('plants')->whereNull('deleted_at')->whereIn('farm_id', $farms->modelKeys())
            ->groupBy('farm_id')->selectRaw('farm_id, count(*) AS total')->pluck('total', 'farm_id');
        $unitCounts = DB::table('land_units')->whereNull('deleted_at')->whereIn('farm_id', $farms->modelKeys())
            ->groupBy('farm_id')->selectRaw('farm_id, count(*) AS total')->pluck('total', 'farm_id');

        return Inertia::render('Farms/Index', [
            'organizations' => $organizations
                ->map(fn (Organization $organization) => [
                    'id' => $organization->id,
                    'name' => $organization->name,
                    'farms' => $farms->where('organization_id', $organization->id)->values()->map(fn (Farm $farm) => [
                        'id' => $farm->id,
                        'name' => $farm->name,
                        'code' => $farm->code,
                        'area_m2' => $farm->area_m2 !== null ? (float) $farm->area_m2 : null,
                        'plants' => (int) ($counts[$farm->id] ?? 0),
                        'land_units' => (int) ($unitCounts[$farm->id] ?? 0),
                        'map_url' => $this->allows($user, $farm, Permission::MapView) ? route('farms.map', $farm) : null,
                        'links' => $this->links($user, $farm),
                    ]),
                ])
                ->filter(fn (array $o) => $o['farms']->isNotEmpty())
                ->values(),
        ]);
    }

    private function allows(User $user, Farm $farm, Permission $permission): bool
    {
        return $user->is_platform_admin || app(AccessManager::class)->canOnFarm($user, $farm, $permission);
    }

    /**
     * Other pages of the farm, offered when the map is turned off for this person.
     *
     * @return list<array{key: string, url: string}>
     */
    private function links(User $user, Farm $farm): array
    {
        if ($this->allows($user, $farm, Permission::MapView)) {
            return [];
        }
        $pages = [
            'harvests' => [Permission::HarvestsView, 'farms.harvests.index'],
            'weather' => [Permission::WeatherView, 'farms.weather'],
            'imagery' => [Permission::ImageryView, 'farms.imagery'],
            'cases' => [Permission::HealthCasesView, 'farms.cases.index'],
            'analytics' => [Permission::ReportsView, 'farms.analytics'],
        ];
        $links = [];
        foreach ($pages as $key => [$permission, $route]) {
            if ($this->allows($user, $farm, $permission)) {
                $links[] = ['key' => $key, 'url' => route($route, $farm)];
            }
        }

        return $links;
    }
}

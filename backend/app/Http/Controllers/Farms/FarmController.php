<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Http\Controllers\Controller;
use App\Http\Presenters\FarmNavigation;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class FarmController extends Controller
{
    /** Every farm the user can open, grouped by organization. */
    public function index(Request $request, FarmNavigation $navigation, AccessManager $access): Response
    {
        /** @var User $user */
        $user = $request->user();

        $organizations = $user->is_platform_admin
            ? Organization::query()->orderBy('name')->get()
            : $user->usableOrganizations()->orderBy('name')->get()
                ->filter(fn (Organization $organization) => $access->canUseWebIn($user, $organization))
                ->values();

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
                        'links' => $navigation->links($user, $farm),
                    ]),
                ])
                ->filter(fn (array $o) => $o['farms']->isNotEmpty())
                ->values(),
        ]);
    }
}

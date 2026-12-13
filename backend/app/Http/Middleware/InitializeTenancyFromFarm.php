<?php

namespace App\Http\Middleware;

use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

/**
 * For web-app routes under /farms/{farm}: checks the user may see the farm, then
 * sets the farm's organization as the tenant so every query below is scoped to it.
 */
class InitializeTenancyFromFarm
{
    public function handle(Request $request, Closure $next): Response
    {
        $farm = $request->route('farm');

        if (! $farm instanceof Farm) {
            abort(404);
        }

        Gate::authorize('view', $farm);

        /** @var Organization $organization */
        $organization = Organization::query()->findOrFail($farm->organization_id);
        tenancy()->initialize($organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($organization->getKey());

        try {
            return $next($request);
        } finally {
            if (tenancy()->initialized) {
                tenancy()->end();
            }
        }
    }
}

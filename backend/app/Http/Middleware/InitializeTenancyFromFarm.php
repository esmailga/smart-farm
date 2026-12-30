<?php

namespace App\Http\Middleware;

use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

/**
 * For web-app routes under /farms/{farm}: checks the user may see the farm on the web,
 * then sets the farm's organization as the tenant so every query below is scoped to it.
 */
class InitializeTenancyFromFarm
{
    public function handle(Request $request, Closure $next): Response
    {
        $farm = $request->route('farm');

        if (! $farm instanceof Farm) {
            abort(404);
        }

        /** @var Organization $organization */
        $organization = Organization::query()->findOrFail($farm->organization_id);
        $user = $request->user();
        abort_unless($user instanceof User && app(AccessManager::class)->canUseWebIn($user, $organization), 403, __('auth.worker_mobile_only'));

        Gate::authorize('view', $farm);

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

<?php

namespace App\Http\Middleware;

use App\Domains\Tenancy\Models\Organization;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bridges Filament's panel tenant to the application-wide tenant context, so that
 * BelongsToOrganization scoping, permissions (teams) and queued jobs all use the
 * organization selected in the panel.
 */
class InitializeTenancyFromFilament
{
    public function handle(Request $request, Closure $next): Response
    {
        $organization = Filament::getTenant();

        if ($organization instanceof Organization) {
            tenancy()->initialize($organization);
            app(PermissionRegistrar::class)->setPermissionsTeamId($organization->getKey());
        }

        return $next($request);
    }

    /**
     * The tenant is ended after the response, not when the pipeline returns: Livewire
     * re-runs this middleware for component updates and only then runs the component,
     * so ending it on return would leave actions and lazy tables without a tenant.
     */
    public function terminate(Request $request, Response $response): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }
    }
}

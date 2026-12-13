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

        try {
            return $next($request);
        } finally {
            if (tenancy()->initialized) {
                tenancy()->end();
            }
        }
    }
}

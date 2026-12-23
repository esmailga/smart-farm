<?php

namespace App\Http\Middleware;

use App\Domains\Access\Services\AccessManager;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The organization panel opens only for members the owner lets into it. */
class RequireOrganizationPanel
{
    public function handle(Request $request, Closure $next): Response
    {
        $organization = Filament::getTenant();
        $user = $request->user();

        if ($organization instanceof Organization) {
            abort_unless($user instanceof User && app(AccessManager::class)->opensPanel($user, $organization), 403);
        }

        return $next($request);
    }
}

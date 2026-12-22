<?php

namespace App\Http\Middleware;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For a module's pages under /farms/{farm}: the person needs the module's permission on
 * this farm (e.g. RequireFarmPermission::class.':map.view').
 */
class RequireFarmPermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $farm = $request->route('farm');
        $user = $request->user();
        abort_unless($farm instanceof Farm && $user instanceof User, 404);

        abort_unless(
            $user->is_platform_admin || app(AccessManager::class)->canOnFarm($user, $farm, Permission::from($permission)),
            403,
        );

        return $next($request);
    }

    /** The middleware string for one permission. */
    public static function for(Permission $permission): string
    {
        return self::class.':'.$permission->value;
    }
}

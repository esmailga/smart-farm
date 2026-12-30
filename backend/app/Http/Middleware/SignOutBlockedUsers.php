<?php

namespace App\Http\Middleware;

use App\Domains\Access\Services\AccessManager;
use App\Models\User;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Someone the platform admin blocks, or a worker whose account is mobile-app-only,
 * is signed out at their next web request rather than kept logged in.
 */
class SignOutBlockedUsers
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return $next($request);
        }

        if (! $user->is_active) {
            $this->signOut($request);

            throw new AuthenticationException(redirectTo: route('login'));
        }

        if (! app(AccessManager::class)->canAccessWeb($user)) {
            $this->signOut($request);

            if ($request->expectsJson()) {
                abort(403, __('auth.worker_mobile_only'));
            }

            return redirect()->route('login')->withErrors(['email' => __('auth.worker_mobile_only')]);
        }

        return $next($request);
    }

    private function signOut(Request $request): void
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }
}

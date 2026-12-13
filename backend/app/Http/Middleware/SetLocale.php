<?php

namespace App\Http\Middleware;

use App\Support\Localization\Locales;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Picks the interface language, in order of priority:
 *   1. ?lang=xx in the URL (remembered in the session and on the user)
 *   2. the signed-in user's saved language
 *   3. the language remembered in the session
 *   4. the default (Arabic)
 *
 * The browser's language is deliberately not used: many users in the target market
 * have phones set to English but expect the system in Arabic.
 */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $requested = $request->query('lang');
        $user = $request->user();

        if (is_string($requested) && Locales::isSupported($requested)) {
            if ($request->hasSession()) {
                $request->session()->put('locale', $requested);
            }
            if ($user && $user->locale !== $requested) {
                $user->forceFill(['locale' => $requested])->saveQuietly();
            }
            $locale = $requested;
        } else {
            $locale = $user?->locale;
            if (! Locales::isSupported($locale) && $request->hasSession()) {
                $locale = $request->session()->get('locale');
            }
        }

        app()->setLocale(Locales::isSupported($locale) ? $locale : Locales::DEFAULT);

        return $next($request);
    }
}

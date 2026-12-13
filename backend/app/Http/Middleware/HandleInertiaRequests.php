<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Localization\Locales;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /** @return array<string, mixed> */
    public function share(Request $request): array
    {
        $locale = app()->getLocale();
        /** @var User|null $user */
        $user = $request->user();

        return [
            ...parent::share($request),
            'locale' => $locale,
            'dir' => Locales::direction($locale),
            'locales' => collect(Locales::SUPPORTED)
                ->map(fn (array $l, string $code) => ['code' => $code, 'name' => $l['name'], 'dir' => $l['dir']])
                ->values(),
            // Only the web app's own strings are sent to the browser.
            'translations' => fn () => trans('web', [], $locale),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'is_platform_admin' => $user->is_platform_admin,
                ] : null,
            ],
        ];
    }
}

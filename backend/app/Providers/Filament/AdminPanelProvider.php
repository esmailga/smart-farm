<?php

namespace App\Providers\Filament;

use App\Filament\Admin\Pages\AdminDashboard;
use App\Filament\Auth\SignIn;
use App\Http\Middleware\SetLocale;
use App\Support\Filament\LanguageSwitcher;
use App\Support\Filament\PanelAppearance;
use App\Support\Filament\PasskeySignIn;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * Platform administration: organizations, users, packages, payment approvals,
 * global catalogues and the full activity log.
 */
class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return PanelAppearance::apply(LanguageSwitcher::register(PasskeySignIn::register($panel)))
            ->id('admin')
            ->path('admin')
            ->login(SignIn::class)
            ->databaseNotifications()
            ->databaseNotificationsPolling('60s')
            ->brandName(fn () => __('app.admin_panel'))
            ->discoverResources(in: app_path('Filament/Admin/Resources'), for: 'App\Filament\Admin\Resources')
            ->discoverPages(in: app_path('Filament/Admin/Pages'), for: 'App\Filament\Admin\Pages')
            ->pages([
                AdminDashboard::class,
            ])
            ->middleware([
                DisableBladeIconComponents::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                SetLocale::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                AuthenticateSession::class,
                SubstituteBindings::class,
                DispatchServingFilamentEvent::class,
                // Not persistent: Livewire update requests already run the web group
                // (cookies, session, locale). Re-running EncryptCookies/StartSession there
                // starts a second, empty session and signs the user out on the next request.
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}

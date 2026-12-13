<?php

namespace App\Providers\Filament;

use App\Domains\Tenancy\Models\Organization;
use App\Http\Middleware\InitializeTenancyFromFilament;
use App\Http\Middleware\SetLocale;
use App\Support\Filament\LanguageSwitcher;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * Organization panel (owners, managers): farms, seasons, members, billing.
 * Each organization is a Filament tenant: /org/{organization-slug}/...
 */
class OrgPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return LanguageSwitcher::register($panel)
            ->default()
            ->id('org')
            ->path('org')
            ->login()
            ->brandName(fn () => __('app.name'))
            ->font('IBM Plex Sans Arabic')
            ->colors([
                'primary' => Color::Green,
            ])
            ->tenant(Organization::class, slugAttribute: 'slug')
            ->tenantMiddleware([
                InitializeTenancyFromFilament::class,
            ], isPersistent: true)
            ->discoverResources(in: app_path('Filament/Org/Resources'), for: 'App\Filament\Org\Resources')
            ->discoverPages(in: app_path('Filament/Org/Pages'), for: 'App\Filament\Org\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->widgets([
                AccountWidget::class,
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
            ], isPersistent: true)
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}

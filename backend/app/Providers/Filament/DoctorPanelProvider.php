<?php

namespace App\Providers\Filament;

use App\Domains\Access\Services\AccessManager;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Auth\SignIn;
use App\Filament\Doctor\Pages\DoctorDashboard;
use App\Filament\Org\Pages\HealthReports;
use App\Filament\Org\Pages\SymptomChecker;
use App\Http\Middleware\InitializeTenancyFromFilament;
use App\Http\Middleware\SetLocale;
use App\Support\Filament\LanguageSwitcher;
use App\Support\Filament\PanelAppearance;
use App\Support\Filament\PasskeySignIn;
use Filament\Actions\Action;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Icons\Heroicon;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * Agricultural doctor panel: the cases, prescriptions and knowledge base of every
 * organization the doctor works for (staff or consultant), one at a time with the
 * organization switcher: /doctor/{organization-slug}/...
 * Only organizations whose farms have the Agricultural Doctor add-on are listed. It offers the
 * engineer workspace's pages too (tasks, fertilization and irrigation plans, crop calendars,
 * stock, equipment); each shows only when the doctor's permissions allow it.
 */
class DoctorPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return PanelAppearance::apply(LanguageSwitcher::register(PasskeySignIn::register($panel)))
            ->id('doctor')
            ->path('doctor')
            ->login(SignIn::class)
            ->profile()
            ->databaseNotifications()
            ->databaseNotificationsPolling('60s')
            ->brandName(fn () => __('app.doctor_panel'))
            ->tenant(Organization::class, slugAttribute: 'slug')
            ->tenantMiddleware([
                InitializeTenancyFromFilament::class,
            ], isPersistent: true)
            // The same pages as the engineer workspace: what each person sees depends on their
            // permissions, so the owner decides how far a doctor's and an engineer's work overlap.
            ->resources(EngineerPanelProvider::RESOURCES)
            ->pages([
                DoctorDashboard::class,
                SymptomChecker::class,
                HealthReports::class,
            ])
            ->userMenuItems([
                'organization' => Action::make('organization')
                    ->label(fn () => __('app.organization_panel'))
                    ->icon(Heroicon::OutlinedBuildingOffice2)
                    ->visible(fn () => ($organization = filament()->getTenant()) instanceof Organization && app(AccessManager::class)->opensPanel(auth()->user(), $organization))
                    ->url(fn () => route('filament.org.tenant', ['tenant' => filament()->getTenant()])),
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
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}

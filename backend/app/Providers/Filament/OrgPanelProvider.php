<?php

namespace App\Providers\Filament;

use App\Domains\Billing\Services\FarmBillingStatus;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Http\Middleware\InitializeTenancyFromFilament;
use App\Http\Middleware\SetLocale;
use App\Support\Filament\LanguageSwitcher;
use App\Support\Filament\PanelAppearance;
use Filament\Actions\Action;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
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
    /** @return list<array{name: string, message: string, read_only: bool}> */
    public static function farmsNeedingRenewal(): array
    {
        $organization = tenant();
        $user = auth()->user();
        if (! $organization instanceof Organization || ! $user) {
            return [];
        }
        $status = app(FarmBillingStatus::class);

        return Farm::query()->orderBy('name')->get()
            ->map(fn (Farm $farm) => ['farm' => $farm, 'status' => $status->of($farm)])
            ->filter(fn (array $row) => in_array($row['status']['state'], ['grace', 'expired', 'pending'], true))
            ->map(fn (array $row) => [
                'name' => $row['farm']->name,
                'message' => __('billing.banner.'.$row['status']['state'], ['date' => $row['status']['ends_at']?->translatedFormat('j F Y')]),
                'read_only' => $row['status']['read_only'],
            ])->values()->all();
    }

    public function panel(Panel $panel): Panel
    {
        return PanelAppearance::apply(LanguageSwitcher::register($panel))
            ->default()
            ->id('org')
            ->path('org')
            ->login()
            ->profile()
            ->databaseNotifications()
            ->databaseNotificationsPolling('60s')
            // Farms in their grace period or read-only, so owners notice before it matters.
            ->renderHook(PanelsRenderHook::CONTENT_START, fn () => view('filament.partials.billing-banner', [
                'farms' => self::farmsNeedingRenewal(),
            ]))
            ->brandName(fn () => __('app.name'))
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
            ->userMenuItems([
                'doctor' => Action::make('doctor')
                    ->label(fn () => __('app.doctor_panel'))
                    ->icon(Heroicon::OutlinedHeart)
                    ->visible(fn () => auth()->user()?->doctorOrganizations()->isNotEmpty() ?? false)
                    ->url(fn () => url('/doctor')),
                'engineer' => Action::make('engineer')
                    ->label(fn () => __('app.engineer_panel'))
                    ->icon(Heroicon::OutlinedWrenchScrewdriver)
                    ->visible(fn () => auth()->user()?->engineerOrganizations()->isNotEmpty() ?? false)
                    ->url(fn () => url('/engineer')),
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

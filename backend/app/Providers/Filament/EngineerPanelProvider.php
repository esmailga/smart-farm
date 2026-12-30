<?php

namespace App\Providers\Filament;

use App\Domains\Access\Services\AccessManager;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Auth\SignIn;
use App\Filament\Engineer\Pages\EngineerDashboard;
use App\Filament\Org\Pages\HealthReports;
use App\Filament\Org\Pages\SymptomChecker;
use App\Filament\Org\Resources\BlueprintUpdateResource;
use App\Filament\Org\Resources\CropCalendarResource;
use App\Filament\Org\Resources\EquipmentResource;
use App\Filament\Org\Resources\FertilizationPlanResource;
use App\Filament\Org\Resources\HealthCaseResource;
use App\Filament\Org\Resources\HealthConditionResource;
use App\Filament\Org\Resources\InventoryBalanceResource;
use App\Filament\Org\Resources\InventoryItemResource;
use App\Filament\Org\Resources\IrrigationPlanResource;
use App\Filament\Org\Resources\LabTestResource;
use App\Filament\Org\Resources\OnSiteVisitRequestResource;
use App\Filament\Org\Resources\PrescriptionResource;
use App\Filament\Org\Resources\SymptomResource;
use App\Filament\Org\Resources\TaskResource;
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
 * Agricultural engineer panel: tasks, fertilization and irrigation plans, crop calendars,
 * stock, equipment and plant health for every organization the engineer works for, one at a
 * time with the organization switcher: /engineer/{organization-slug}/...
 * Only organizations whose farms have the Agricultural Engineer add-on are listed. The pages
 * are the organization panel's own, with the same permissions, limited to those farms.
 */
class EngineerPanelProvider extends PanelProvider
{
    /**
     * The pages of the engineer and doctor workspaces. Each shows only when the person's
     * permissions allow it, so with the same permissions both workspaces show the same pages.
     */
    public const RESOURCES = [
        TaskResource::class,
        FertilizationPlanResource::class,
        IrrigationPlanResource::class,
        LabTestResource::class,
        CropCalendarResource::class,
        InventoryBalanceResource::class,
        InventoryItemResource::class,
        EquipmentResource::class,
        HealthCaseResource::class,
        // No menu entry for those who can't sign: a case's Prescriptions tab opens signed prescriptions here to read.
        PrescriptionResource::class,
        HealthConditionResource::class,
        SymptomResource::class,
        BlueprintUpdateResource::class,
        OnSiteVisitRequestResource::class,
    ];

    public function panel(Panel $panel): Panel
    {
        return PanelAppearance::apply(LanguageSwitcher::register(PasskeySignIn::register($panel)))
            ->id('engineer')
            ->path('engineer')
            ->login(SignIn::class)
            ->profile()
            ->databaseNotifications()
            ->databaseNotificationsPolling('60s')
            ->brandName(fn () => __('app.engineer_panel'))
            ->tenant(Organization::class, slugAttribute: 'slug')
            ->tenantMiddleware([
                InitializeTenancyFromFilament::class,
            ], isPersistent: true)
            ->resources(self::RESOURCES)
            ->pages([
                EngineerDashboard::class,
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

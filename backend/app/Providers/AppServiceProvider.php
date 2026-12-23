<?php

namespace App\Providers;

use App\Domains\Access\Actions\PasskeyRegistrationOptions;
use App\Domains\Access\Actions\StoreNewPasskey;
use App\Domains\Access\Actions\VerifyActivePasskey;
use App\Domains\Access\Models\Passkey;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Access\Services\AccessMemory;
use App\Domains\Access\Services\PasskeyOffer;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Policies\LabTestPolicy;
use App\Domains\Analytics\Models\FarmCost;
use App\Domains\Analytics\Policies\FarmCostPolicy;
use App\Domains\Analytics\Services\SeasonFacts;
use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Enums\FeatureType;
use App\Domains\Billing\Services\BillingSettings;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Billing\Services\FarmBillingStatus;
use App\Domains\Billing\Services\PlatformAnalytics;
use App\Domains\Billing\Support\ReadOnlyFarms;
use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Blueprints\Models\BlueprintLink;
use App\Domains\Blueprints\Models\PlanBlueprint;
use App\Domains\Blueprints\Policies\BlueprintLinkPolicy;
use App\Domains\Blueprints\Services\BlueprintUpdates;
use App\Domains\Calendar\Models\CropCalendar;
use App\Domains\Calendar\Models\StageObservation;
use App\Domains\Calendar\Policies\CropCalendarPolicy;
use App\Domains\Calendar\Policies\StageObservationPolicy;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\CropVariety;
use App\Domains\Catalogue\Models\Rootstock;
use App\Domains\Catalogue\Policies\CatalogueItemPolicy;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Equipment\Models\Equipment;
use App\Domains\Equipment\Models\EquipmentHourReading;
use App\Domains\Equipment\Models\EquipmentType;
use App\Domains\Equipment\Models\MaintenanceLog;
use App\Domains\Equipment\Policies\EquipmentLogPolicy;
use App\Domains\Equipment\Policies\EquipmentPolicy;
use App\Domains\Equipment\Policies\EquipmentTypePolicy;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Models\PlantNote;
use App\Domains\Farms\Models\PlantStem;
use App\Domains\Farms\Models\Season;
use App\Domains\Farms\Policies\FarmPolicy;
use App\Domains\Farms\Policies\LandUnitPolicy;
use App\Domains\Farms\Policies\PlantNotePolicy;
use App\Domains\Farms\Policies\PlantPolicy;
use App\Domains\Farms\Policies\PlantStemPolicy;
use App\Domains\Farms\Policies\SeasonPolicy;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Fertilization\Models\FertilizerApplication;
use App\Domains\Fertilization\Policies\FertilizationPlanPolicy;
use App\Domains\Fertilization\Policies\FertilizerApplicationPolicy;
use App\Domains\Harvest\Models\Fruit;
use App\Domains\Harvest\Policies\FruitPolicy;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\HealthCondition;
use App\Domains\Health\Models\Symptom;
use App\Domains\Health\Policies\HealthCasePolicy;
use App\Domains\Health\Policies\KnowledgeItemPolicy;
use App\Domains\Health\Services\KnowledgeBase;
use App\Domains\Inventory\Models\Harvest;
use App\Domains\Inventory\Models\HarvestGrade;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\StockMovement;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Policies\HarvestGradePolicy;
use App\Domains\Inventory\Policies\HarvestPolicy;
use App\Domains\Inventory\Policies\InventoryItemPolicy;
use App\Domains\Inventory\Policies\StockMovementPolicy;
use App\Domains\Inventory\Policies\WarehousePolicy;
use App\Domains\Irrigation\Models\IrrigationAsset;
use App\Domains\Irrigation\Models\IrrigationPlan;
use App\Domains\Irrigation\Models\Watering;
use App\Domains\Irrigation\Policies\IrrigationAssetPolicy;
use App\Domains\Irrigation\Policies\IrrigationPlanPolicy;
use App\Domains\Irrigation\Policies\WateringPolicy;
use App\Domains\Professionals\Models\ProfessionalRequest;
use App\Domains\Professionals\Policies\ProfessionalRequestPolicy;
use App\Domains\Reference\Models\UnitOverride;
use App\Domains\Reference\Policies\UnitOverridePolicy;
use App\Domains\Reference\Services\UnitConverter;
use App\Domains\Reports\Reports\FarmOverviewReport;
use App\Domains\Reports\Reports\HarvestSummaryReport;
use App\Domains\Reports\Reports\ImageryReport;
use App\Domains\Reports\Reports\WeatherReport;
use App\Domains\Reports\Reports\YieldReport;
use App\Domains\Reports\Services\ReportRegistry;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Policies\TaskPolicy;
use App\Domains\Tenancy\Models\Membership;
use App\Domains\Tenancy\Models\Organization;
use App\Domains\Tenancy\Policies\MembershipPolicy;
use App\Domains\Weather\Contracts\ForecastProvider;
use App\Domains\Weather\Contracts\HistoryProvider;
use App\Domains\Weather\Services\MetNorwayClient;
use App\Domains\Weather\Services\NasaPowerClient;
use App\Http\Responses\PanelLoginResponse;
use App\Http\Responses\PasskeyLoginResponse;
use App\Models\User;
use App\Support\LocalDay;
use App\Support\Localization\Locales;
use Filament\Auth\Http\Responses\Contracts\LoginResponse as PanelLoginResponseContract;
use Filament\Forms\Components\DateTimePicker;
use Filament\Schemas\Schema;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Contracts\PasskeyLoginResponse as PasskeyLoginResponseContract;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Events\PasskeyVerified;
use Laravel\Passkeys\Passkeys;
use Laravel\Pennant\Feature;
use Spatie\Activitylog\Models\Activity;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(Entitlements::class);
        $this->app->scoped(FarmBillingStatus::class);
        $this->app->scoped(BillingSettings::class);
        $this->app->scoped(UnitConverter::class);
        $this->app->scoped(CropCatalogue::class);
        $this->app->scoped(KnowledgeBase::class);
        $this->app->scoped(SeasonFacts::class);
        $this->app->scoped(PlatformAnalytics::class);
        AccessMemory::register($this->app);
        $this->app->scoped(AccessManager::class);
        $this->app->bind(GenerateRegistrationOptions::class, PasskeyRegistrationOptions::class);
        $this->app->bind(StorePasskey::class, StoreNewPasskey::class);
        $this->app->bind(VerifyPasskey::class, VerifyActivePasskey::class);
        $this->app->singleton(PasskeyLoginResponseContract::class, PasskeyLoginResponse::class);
        $this->app->bind(PanelLoginResponseContract::class, PanelLoginResponse::class);
        $this->app->bind(ForecastProvider::class, MetNorwayClient::class);
        $this->app->bind(HistoryProvider::class, NasaPowerClient::class);
        $this->app->singleton(ReportRegistry::class, function (): ReportRegistry {
            $registry = new ReportRegistry;
            $registry->register(FarmOverviewReport::class);
            $registry->register(HarvestSummaryReport::class);
            $registry->register(YieldReport::class);
            $registry->register(WeatherReport::class);
            $registry->register(ImageryReport::class);

            return $registry;
        });
    }

    public function boot(): void
    {
        // Catch lazy loading, silently discarded attributes and missing attributes early.
        Model::shouldBeStrict(! $this->app->isProduction());

        Gate::policy(Farm::class, FarmPolicy::class);
        Gate::policy(Season::class, SeasonPolicy::class);
        Gate::policy(LandUnit::class, LandUnitPolicy::class);
        Gate::policy(Plant::class, PlantPolicy::class);
        Gate::policy(PlantNote::class, PlantNotePolicy::class);
        Gate::policy(PlantStem::class, PlantStemPolicy::class);
        Gate::policy(FertilizationPlan::class, FertilizationPlanPolicy::class);
        Gate::policy(FertilizerApplication::class, FertilizerApplicationPolicy::class);
        Gate::policy(Task::class, TaskPolicy::class);
        Gate::policy(Membership::class, MembershipPolicy::class);
        Gate::policy(ProfessionalRequest::class, ProfessionalRequestPolicy::class);
        Gate::policy(UnitOverride::class, UnitOverridePolicy::class);
        Gate::policy(IrrigationAsset::class, IrrigationAssetPolicy::class);
        Gate::policy(IrrigationPlan::class, IrrigationPlanPolicy::class);
        Gate::policy(Watering::class, WateringPolicy::class);
        Gate::policy(CropCalendar::class, CropCalendarPolicy::class);
        Gate::policy(StageObservation::class, StageObservationPolicy::class);
        Gate::policy(EquipmentType::class, EquipmentTypePolicy::class);
        Gate::policy(Equipment::class, EquipmentPolicy::class);
        Gate::policy(EquipmentHourReading::class, EquipmentLogPolicy::class);
        Gate::policy(MaintenanceLog::class, EquipmentLogPolicy::class);
        Gate::policy(Crop::class, CatalogueItemPolicy::class);
        Gate::policy(CropVariety::class, CatalogueItemPolicy::class);
        Gate::policy(Rootstock::class, CatalogueItemPolicy::class);
        Gate::policy(Warehouse::class, WarehousePolicy::class);
        Gate::policy(HarvestGrade::class, HarvestGradePolicy::class);
        Gate::policy(InventoryItem::class, InventoryItemPolicy::class);
        Gate::policy(StockMovement::class, StockMovementPolicy::class);
        Gate::policy(Harvest::class, HarvestPolicy::class);
        Gate::policy(Fruit::class, FruitPolicy::class);
        Gate::policy(Symptom::class, KnowledgeItemPolicy::class);
        Gate::policy(HealthCondition::class, KnowledgeItemPolicy::class);
        Gate::policy(HealthCase::class, HealthCasePolicy::class);
        Gate::policy(LabTest::class, LabTestPolicy::class);
        Gate::policy(FarmCost::class, FarmCostPolicy::class);
        Gate::policy(BlueprintLink::class, BlueprintLinkPolicy::class);

        // UUID route parameters: a malformed id is a 404, not a database error.
        foreach (['farm', 'plant', 'landUnit', 'case', 'photo', 'prescription', 'application'] as $parameter) {
            Route::pattern($parameter, '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}');
        }

        // On phones every panel list shows each row as a card instead of scrolling sideways.
        // Dates read "20 August 2026", the order used in both languages.
        Table::configureUsing(fn (Table $table) => $table->stackedOnMobile()
            ->defaultDateDisplayFormat('j F Y')->defaultDateTimeDisplayFormat('j F Y H:i'));
        // Times in the panels are read and typed by the clock of the organization, or of the platform admin.
        FilamentTimezone::set(fn () => tenant()?->timezone ?? auth()->user()?->timezone ?? LocalDay::DEFAULT_TIMEZONE);
        // On computers long words wrap, so that a table's last columns and its actions stay on the page.
        Column::configureUsing(fn (Column $column) => $column->wrapHeader());
        TextColumn::configureUsing(fn (TextColumn $column) => $column->wrap());
        Schema::configureUsing(fn (Schema $schema) => $schema
            ->defaultDateDisplayFormat('j F Y')->defaultDateTimeDisplayFormat('j F Y H:i'));
        DateTimePicker::configureUsing(fn (DateTimePicker $picker) => $picker
            ->defaultDateDisplayFormat('j F Y')->defaultDateTimeDisplayFormat('j F Y H:i'));

        Passkeys::usePasskeyModel(Passkey::class);

        $this->definePackageFeatures();
        ReadOnlyFarms::register();
        AccessMemory::watch($this->app);
        $this->followBlueprints();
        $this->addActivityContext();
        $this->logAuthenticationEvents();
    }

    /**
     * Every boolean FeatureCode becomes a Pennant feature scoped to a Farm:
     *   Feature::for($farm)->active('analytics.advanced')
     */
    private function definePackageFeatures(): void
    {
        foreach (FeatureCode::cases() as $code) {
            if ($code->type() !== FeatureType::Boolean) {
                continue;
            }

            Feature::define($code->value, function (mixed $scope) use ($code): bool {
                return $scope instanceof Farm
                    && app(Entitlements::class)->enabled($scope, $code);
            });
        }
    }

    /** Clients' copies of platform records are linked to them, so later changes can be offered. */
    private function followBlueprints(): void
    {
        foreach (BlueprintKind::cases() as $kind) {
            $model = $kind->model();
            $model::created(fn (Model $record) => app(BlueprintUpdates::class)->linkRecord($record));
            $model::deleted(fn (Model $record) => app(BlueprintUpdates::class)->unlink($record));
            if (in_array($kind, [BlueprintKind::Calendar, BlueprintKind::Fertilization, BlueprintKind::Irrigation], true)) {
                $model::updated(function (Model $record): void {
                    if ($record->wasChanged(['crop_id', 'crop_variety_id'])) {
                        app(BlueprintUpdates::class)->unlink($record);
                        app(BlueprintUpdates::class)->linkRecord($record);
                    }
                });
            }
        }
        PlanBlueprint::deleted(fn (PlanBlueprint $blueprint) => BlueprintLink::query()->withoutGlobalScopes()
            ->where('kind', $blueprint->kind)->where('source_id', $blueprint->id)->update(['pending_count' => 0]));
    }

    /** Adds organization, farm and request details to every activity log entry. */
    private function addActivityContext(): void
    {
        Activity::creating(function (Activity $activity): void {
            $subject = $activity->subject;

            $organizationId = tenancy()->initialized ? tenant()->getTenantKey() : null;
            if ($subject instanceof Model) {
                // Read raw attributes: not every model has these columns (strict mode throws on missing ones).
                $organizationId = $subject->getAttributes()['organization_id'] ?? $organizationId;
                if ($subject instanceof Organization) {
                    $organizationId = $subject->getKey();
                }
                $activity->setAttribute('farm_id', $subject instanceof Farm
                    ? $subject->getKey()
                    : ($subject->getAttributes()['farm_id'] ?? null));
            }

            $activity->setAttribute('organization_id', $organizationId);

            if ($this->app->runningInConsole() && ! $this->app->runningUnitTests()) {
                $activity->setAttribute('channel', 'console');

                return;
            }

            $request = request();
            $activity->setAttribute('ip_address', $request->ip());
            $activity->setAttribute('user_agent', $request->userAgent());
            $activity->setAttribute('channel', match (true) {
                $request->is('api/sync/*', 'api/*/sync/*') => 'mobile',
                $request->is('api/*') => 'api',
                default => 'web',
            });
        });
    }

    private function logAuthenticationEvents(): void
    {
        Event::listen(Login::class, function (Login $event): void {
            if ($event->user instanceof User) {
                $attributes = ['last_login_at' => now()];

                // A language picked on the sign-in page (?lang=) wins over the saved one
                // and becomes the account's language.
                $picked = request()->hasSession() ? request()->session()->get('locale') : null;
                if (is_string($picked) && Locales::isSupported($picked)) {
                    $attributes['locale'] = $picked;
                }

                $event->user->forceFill($attributes)->saveQuietly();
                activity('auth')->causedBy($event->user)->event('login')
                    ->withProperties(request()->routeIs('passkey.login') ? ['method' => 'passkey'] : [])
                    ->log('login');
            }
        });

        // This phone has a passkey for this person, so a password sign-in here no longer offers one.
        Event::listen([PasskeyRegistered::class, PasskeyVerified::class], function (PasskeyRegistered|PasskeyVerified $event): void {
            if ($event->user instanceof User) {
                app(PasskeyOffer::class)->rememberSaved($event->user);
            }
        });

        Event::listen(PasskeyRegistered::class, fn (PasskeyRegistered $event) => $this->logPasskey('passkey_saved', $event));
        Event::listen(PasskeyDeleted::class, fn (PasskeyDeleted $event) => $this->logPasskey('passkey_removed', $event));

        Event::listen(Logout::class, function (Logout $event): void {
            if ($event->user instanceof User) {
                activity('auth')->causedBy($event->user)->event('logout')->log('logout');
            }
        });

        Event::listen(Failed::class, function (Failed $event): void {
            activity('auth')
                ->event('login_failed')
                ->withProperties(['email' => $event->credentials['email'] ?? null])
                ->log('login_failed');
        });
    }

    private function logPasskey(string $event, PasskeyRegistered|PasskeyDeleted $passkey): void
    {
        if ($passkey->user instanceof User) {
            activity('auth')->causedBy($passkey->user)->event($event)
                ->withProperties(['name' => $passkey->passkey->name])->log($event);
        }
    }
}

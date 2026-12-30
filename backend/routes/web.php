<?php

use App\Domains\Access\Enums\Permission;
use App\Domains\Analytics\Services\AnalyticsAccess;
use App\Http\Controllers\Auth\ConfirmPasswordController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasskeyController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Billing\BillingFileController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Farms\AnalyticsController;
use App\Http\Controllers\Farms\FarmController;
use App\Http\Controllers\Farms\FarmMapController;
use App\Http\Controllers\Farms\FarmMapSettingsController;
use App\Http\Controllers\Farms\FarmOutlineController;
use App\Http\Controllers\Farms\FertilizerApplicationController;
use App\Http\Controllers\Farms\FruitController;
use App\Http\Controllers\Farms\HarvestController;
use App\Http\Controllers\Farms\HarvestPlanController;
use App\Http\Controllers\Farms\HealthCaseController;
use App\Http\Controllers\Farms\ImageryController;
use App\Http\Controllers\Farms\IrrigationAssetController;
use App\Http\Controllers\Farms\LandUnitController;
use App\Http\Controllers\Farms\OnSiteVisitController;
use App\Http\Controllers\Farms\PlantController;
use App\Http\Controllers\Farms\PlantNoteController;
use App\Http\Controllers\Farms\PlantPlacementController;
use App\Http\Controllers\Farms\PlantStemController;
use App\Http\Controllers\Farms\SampleController;
use App\Http\Controllers\Farms\StageObservationController;
use App\Http\Controllers\Farms\TagController;
use App\Http\Controllers\Farms\TaskController;
use App\Http\Controllers\Farms\TreatmentController;
use App\Http\Controllers\Farms\WateringController;
use App\Http\Controllers\Farms\WeatherController;
use App\Http\Controllers\ImageUploadController;
use App\Http\Middleware\EnsureFarmWritable;
use App\Http\Middleware\InitializeTenancyFromFarm;
use App\Http\Middleware\RequireFarmPermission;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:20,1');
    Route::get('/forgot-password', [PasswordResetController::class, 'request'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'send'])->name('password.email')->middleware('throttle:6,1,forgot-password');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'update'])->name('password.update')->middleware('throttle:6,1,reset-password');
});

Route::middleware('auth')->group(function (): void {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    // Face ID and fingerprint. Saving, removing and signing in are routes of laravel/passkeys.
    Route::get('/account/passkeys', [PasskeyController::class, 'index'])->name('passkeys.index')->middleware('password.confirm');
    Route::get('/confirm-password', [ConfirmPasswordController::class, 'create'])->name('password.confirm');
    Route::post('/confirm-password', [ConfirmPasswordController::class, 'store'])->middleware('throttle:6,1,confirm-password');

    Route::get('/farms', [FarmController::class, 'index'])->name('farms.index');
    Route::get('/geocode', [FarmMapSettingsController::class, 'geocode'])->name('geocode')->middleware('throttle:30,1');
    // Printed on QR tags: keep this address stable.
    Route::get('/t/{code}', [TagController::class, 'show'])->name('tags.show')->where('code', '[A-Za-z0-9\-_.]+');

    // Any uploaded image, for platform admins comparing repeated pictures.
    Route::get('/image-uploads/{upload}', ImageUploadController::class)->name('image-uploads.show')->whereUuid('upload');

    // Billing files for organization owners and platform admins.
    Route::get('/billing/invoices/{invoice}/pdf', [BillingFileController::class, 'invoice'])->name('billing.invoices.pdf')->whereUuid('invoice');
    Route::get('/billing/payments/{payment}/receipt', [BillingFileController::class, 'receipt'])->name('billing.payments.receipt')->whereUuid('payment');

    Route::prefix('/farms/{farm}')
        ->middleware([InitializeTenancyFromFarm::class, EnsureFarmWritable::class])
        ->name('farms.')
        ->scopeBindings()
        ->group(function (): void {
            Route::get('/map', [FarmMapController::class, 'show'])->name('map')->middleware(RequireFarmPermission::for(Permission::MapView));
            Route::get('/map/features', [FarmMapController::class, 'features'])->name('map.features')->middleware(RequireFarmPermission::for(Permission::MapView));
            Route::put('/map-lock', [FarmMapSettingsController::class, 'updateLock'])->name('map-lock.update');
            Route::put('/outline', [FarmOutlineController::class, 'update'])->name('outline.update');
            Route::post('/outline/import', [FarmOutlineController::class, 'import'])->name('outline.import');

            Route::post('/land-units', [LandUnitController::class, 'store'])->name('land-units.store');
            Route::post('/land-units/import', [LandUnitController::class, 'import'])->name('land-units.import');
            Route::patch('/land-units/{landUnit}', [LandUnitController::class, 'update'])->name('land-units.update');
            Route::get('/land-units/{landUnit}/deletion', [LandUnitController::class, 'deletion'])->name('land-units.deletion');
            Route::delete('/land-units/{landUnit}', [LandUnitController::class, 'destroy'])->name('land-units.destroy');

            Route::post('/plants', [PlantController::class, 'store'])->name('plants.store');
            Route::post('/plants/select', [PlantController::class, 'select'])->name('plants.select');
            Route::post('/plants/bulk', [PlantController::class, 'bulk'])->name('plants.bulk');
            Route::post('/plants/move', [PlantController::class, 'move'])->name('plants.move');
            Route::post('/plants/grid', [PlantPlacementController::class, 'grid'])->name('plants.grid');
            Route::post('/plants/import', [PlantPlacementController::class, 'import'])->name('plants.import');
            Route::get('/plants/import/template', [PlantPlacementController::class, 'template'])->name('plants.import-template');
            Route::get('/plants/{plant}', [PlantController::class, 'show'])->name('plants.show');
            Route::get('/plants/{plant}/panel', [PlantController::class, 'panel'])->name('plants.panel');
            Route::get('/plants/{plant}/qr.svg', [PlantController::class, 'qr'])->name('plants.qr');
            Route::patch('/plants/{plant}', [PlantController::class, 'update'])->name('plants.update');
            Route::delete('/plants/{plant}', [PlantController::class, 'destroy'])->name('plants.destroy');
            Route::get('/plants/{plant}/timeline', [PlantNoteController::class, 'timeline'])->name('plants.timeline');
            Route::post('/plants/{plant}/notes', [PlantNoteController::class, 'store'])->name('plants.notes.store');
            Route::delete('/plants/{plant}/notes/{note}', [PlantNoteController::class, 'destroy'])->name('plants.notes.destroy')->withoutScopedBindings();
            Route::get('/plant-photos/{photo}', [PlantNoteController::class, 'photo'])->name('plant-photos.show')->withoutScopedBindings();

            // Banana mats: stems (pseudostems) of one mat, and desuckering rounds.
            Route::post('/plants/{plant}/stems', [PlantStemController::class, 'store'])->name('plants.stems.store')->withoutScopedBindings();
            Route::post('/plants/{plant}/stems/undo', [PlantStemController::class, 'undoMoveUp'])->name('plants.stems.undo')->withoutScopedBindings();
            Route::patch('/stems/{stem}', [PlantStemController::class, 'update'])->name('stems.update')->withoutScopedBindings();
            Route::post('/stems/{stem}/remove', [PlantStemController::class, 'remove'])->name('stems.remove')->withoutScopedBindings();
            Route::post('/stems/{stem}/restore', [PlantStemController::class, 'restore'])->name('stems.restore')->withoutScopedBindings();
            Route::post('/desuckerings', [PlantStemController::class, 'desucker'])->name('desuckerings.store');

            Route::get('/labels', [PlantController::class, 'labels'])->name('labels');

            Route::post('/irrigation-assets', [IrrigationAssetController::class, 'store'])->name('irrigation-assets.store');
            Route::patch('/irrigation-assets/{irrigationAsset}', [IrrigationAssetController::class, 'update'])->name('irrigation-assets.update');
            Route::delete('/irrigation-assets/{irrigationAsset}', [IrrigationAssetController::class, 'destroy'])->name('irrigation-assets.destroy');

            Route::post('/stage-observations', [StageObservationController::class, 'store'])->name('stage-observations.store');

            Route::post('/tasks', [TaskController::class, 'store'])->name('tasks.store');
            Route::post('/tasks/{task}/complete', [TaskController::class, 'complete'])->name('tasks.complete')->withoutScopedBindings();
            Route::delete('/tasks/{task}', [TaskController::class, 'destroy'])->name('tasks.destroy')->withoutScopedBindings();

            Route::post('/fertilizer-applications', [FertilizerApplicationController::class, 'store'])->name('fertilizer-applications.store');
            Route::post('/waterings', [WateringController::class, 'store'])->name('waterings.store');

            Route::get('/cases', [HealthCaseController::class, 'index'])->name('cases.index');
            Route::get('/map/health', [HealthCaseController::class, 'map'])->name('map.health');
            Route::get('/cases/new', [HealthCaseController::class, 'create'])->name('cases.create');
            Route::post('/cases', [HealthCaseController::class, 'store'])->name('cases.store');
            Route::get('/cases/{case}', [HealthCaseController::class, 'show'])->name('cases.show')->withoutScopedBindings();
            Route::get('/case-photos/{photo}', [HealthCaseController::class, 'photo'])->name('case-photos.show')->withoutScopedBindings();
            Route::post('/on-site-visits', [OnSiteVisitController::class, 'store'])->name('on-site-visits.store');
            Route::get('/map/tests', [SampleController::class, 'map'])->name('map.tests')->middleware(RequireFarmPermission::for(Permission::MapView));
            Route::get('/samples/{test}', [SampleController::class, 'show'])->name('samples.show')->whereUuid('test')->withoutScopedBindings();
            Route::post('/samples/{test}', [SampleController::class, 'store'])->name('samples.store')->whereUuid('test')->withoutScopedBindings();
            Route::get('/prescriptions/{prescription}/pdf', [TreatmentController::class, 'pdf'])->name('prescriptions.pdf')->withoutScopedBindings();
            Route::get('/treatments/{application}', [TreatmentController::class, 'show'])->name('treatments.show')->withoutScopedBindings();
            Route::post('/treatments/{application}', [TreatmentController::class, 'store'])->name('treatments.store')->withoutScopedBindings();

            Route::get('/harvests', [HarvestController::class, 'index'])->name('harvests.index')->middleware(RequireFarmPermission::for(Permission::HarvestsView));
            Route::post('/harvests', [HarvestController::class, 'store'])->name('harvests.store');
            Route::get('/harvests/yield', [HarvestController::class, 'yield'])->name('harvests.yield')->middleware(RequireFarmPermission::for(Permission::HarvestsView));
            Route::post('/harvests/{harvest}/cancel', [HarvestController::class, 'cancel'])->name('harvests.cancel')->withoutScopedBindings();
            Route::get('/lots/{lot}', [HarvestController::class, 'lot'])->name('lots.show')->middleware(RequireFarmPermission::for(Permission::HarvestsView))->withoutScopedBindings();
            Route::post('/lots/{lot}/out', [HarvestController::class, 'lotOut'])->name('lots.out')->withoutScopedBindings();
            Route::post('/lots/{lot}/correct', [HarvestController::class, 'correctLot'])->name('lots.correct')->withoutScopedBindings();

            Route::post('/analytics/reports', [AnalyticsController::class, 'store'])->name('analytics.reports.store');
            Route::put('/analytics/reports/{report}', [AnalyticsController::class, 'update'])->name('analytics.reports.update')->whereUuid('report')->withoutScopedBindings();
            Route::delete('/analytics/reports/{report}', [AnalyticsController::class, 'destroy'])->name('analytics.reports.destroy')->whereUuid('report')->withoutScopedBindings();
            Route::get('/analytics/{tab}/export', [AnalyticsController::class, 'export'])->name('analytics.export')->whereIn('tab', AnalyticsAccess::TABS_ORDER)->middleware(RequireFarmPermission::for(Permission::ReportsExport));
            Route::get('/analytics/{tab?}', [AnalyticsController::class, 'show'])->name('analytics')->whereIn('tab', AnalyticsAccess::TABS_ORDER)->middleware(RequireFarmPermission::for(Permission::ReportsView));

            Route::post('/harvest-plans', [HarvestPlanController::class, 'store'])->name('harvest-plans.store');
            Route::post('/harvest-plans/{plan}/task', [HarvestPlanController::class, 'task'])->name('harvest-plans.task')->withoutScopedBindings();
            Route::post('/harvest-plans/{plan}/cancel', [HarvestPlanController::class, 'cancel'])->name('harvest-plans.cancel')->withoutScopedBindings();

            Route::get('/weather', [WeatherController::class, 'show'])->name('weather')->middleware(RequireFarmPermission::for(Permission::WeatherView));
            Route::get('/weather/report', [WeatherController::class, 'report'])->name('weather.report')->middleware(RequireFarmPermission::for(Permission::WeatherView));
            Route::put('/weather/settings', [WeatherController::class, 'settings'])->name('weather.settings')->middleware(RequireFarmPermission::for(Permission::WeatherView));

            Route::get('/imagery', [ImageryController::class, 'show'])->name('imagery')->middleware(RequireFarmPermission::for(Permission::ImageryView));
            Route::get('/map/imagery', [ImageryController::class, 'layer'])->name('map.imagery')->middleware(RequireFarmPermission::for(Permission::ImageryView));
            Route::get('/map/imagery/{scene}/weak-spots', [ImageryController::class, 'weakSpots'])->name('map.imagery.weak-spots')->middleware(RequireFarmPermission::for(Permission::ImageryView))->withoutScopedBindings();
            Route::post('/imagery/refresh', [ImageryController::class, 'refresh'])->name('imagery.refresh')->middleware(RequireFarmPermission::for(Permission::ImageryView));
            Route::get('/imagery-overlays/{overlay}', [ImageryController::class, 'overlay'])->name('imagery.overlay')->middleware(RequireFarmPermission::for(Permission::ImageryView))->withoutScopedBindings();

            Route::get('/fruit', [FruitController::class, 'index'])->name('fruit.index')->middleware(RequireFarmPermission::for(Permission::FruitView));
            Route::get('/fruit/labels', [FruitController::class, 'labels'])->name('fruit.labels')->middleware(RequireFarmPermission::for(Permission::FruitView));
            Route::post('/fruit-counts', [FruitController::class, 'storeAreaCount'])->name('fruit-counts.store');
            Route::get('/land-units/{landUnit}/sample-plants', [FruitController::class, 'samplePlants'])->name('land-units.sample-plants')->withoutScopedBindings();
            Route::get('/plants/{plant}/fruit', [FruitController::class, 'plant'])->name('plants.fruit')->middleware(RequireFarmPermission::for(Permission::FruitView))->withoutScopedBindings();
            Route::post('/plants/{plant}/fruit-counts', [FruitController::class, 'storePlantCount'])->name('plants.fruit-counts.store')->withoutScopedBindings();
            Route::post('/plants/{plant}/fruits', [FruitController::class, 'tag'])->name('plants.fruits.store')->withoutScopedBindings();
            Route::get('/fruits/{fruit}', [FruitController::class, 'show'])->name('fruits.show')->middleware(RequireFarmPermission::for(Permission::FruitView))->withoutScopedBindings();
            Route::patch('/fruits/{fruit}', [FruitController::class, 'update'])->name('fruits.update')->withoutScopedBindings();
            Route::post('/fruits/{fruit}/measurements', [FruitController::class, 'measure'])->name('fruits.measurements.store')->withoutScopedBindings();
            Route::get('/fruit-photos/{measurement}', [FruitController::class, 'photo'])->name('fruit-photos.show')->middleware(RequireFarmPermission::for(Permission::FruitView))->withoutScopedBindings();
        });
});

// Unknown addresses go through the web middleware too, so "page not found" is in the person's language.
Route::fallback(fn () => abort(404));

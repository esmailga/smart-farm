<?php

use App\Domains\Analytics\Services\ScheduledReports;
use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\BillingLifecycle;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Models\Farm;
use App\Domains\Imagery\Jobs\RefreshFarmImagery;
use App\Domains\Imagery\Services\ImageryRefresher;
use App\Domains\Tasks\Services\TaskBoard;
use App\Domains\Weather\Models\WeatherLocation;
use App\Domains\Weather\Services\WeatherAlerts;
use App\Domains\Weather\Services\WeatherSync;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('tasks:fertilization', function (TaskBoard $board) {
    $this->info(__('messages.tasks_created', ['count' => $board->createDueFertilizationTasks()]));
})->purpose('Create tasks for fertilization plan lines whose crop calendar stage is due today');

Schedule::command('tasks:fertilization')->dailyAt('05:00')->withoutOverlapping();

Artisan::command('tasks:irrigation', function (TaskBoard $board) {
    $this->info(__('messages.tasks_created', ['count' => $board->createDueIrrigationTasks()]));
})->purpose('Create watering tasks for irrigation plans whose watering is due');

Schedule::command('tasks:irrigation')->dailyAt('05:05')->withoutOverlapping();

Artisan::command('weather:forecast {--force : Download even when the last forecast has not expired}', function (WeatherSync $sync, WeatherAlerts $alerts) {
    $farms = Farm::query()->withoutGlobalScopes()->where('is_active', true)->whereNull('deleted_at')->get();
    $locations = [];
    foreach ($farms as $farm) {
        if ($location = $sync->locationFor($farm)) {
            $locations[$location->id] = $location;
        }
    }
    $updated = 0;
    foreach ($locations as $location) {
        try {
            $updated += (int) $sync->refreshForecast($location, (bool) $this->option('force'));
        } catch (Throwable $e) {
            report($e);
            $this->warn("{$location->latitude},{$location->longitude}: {$e->getMessage()}");
        }
    }
    $raised = $farms->sum(fn (Farm $farm) => $alerts->evaluate($farm)->count());
    $this->info(__('messages.weather_updated', ['locations' => $updated, 'alerts' => $raised]));
})->purpose('Download forecasts for every farm (MET Norway) and raise weather alerts');

Artisan::command('weather:history', function (WeatherSync $sync) {
    $days = 0;
    foreach (WeatherLocation::query()->whereHas('farms')->get() as $location) {
        try {
            $days += $sync->refreshHistory($location);
        } catch (Throwable $e) {
            report($e);
            $this->warn("{$location->latitude},{$location->longitude}: {$e->getMessage()}");
        }
    }
    $this->info(__('messages.weather_history_updated', ['days' => $days]));
})->purpose('Load measured daily weather for every farm location (NASA POWER)');

Artisan::command('imagery:refresh {--farm= : Only this farm (id)} {--sync : Process now instead of queueing}', function (Entitlements $entitlements, ImageryRefresher $refresher) {
    $farms = Farm::query()->withoutGlobalScopes()->where('is_active', true)->whereNull('deleted_at')
        ->when($this->option('farm'), fn ($q, $id) => $q->whereKey($id))->get()
        ->filter(fn (Farm $farm) => $entitlements->enabled($farm, FeatureCode::SatelliteImagery));
    foreach ($farms as $farm) {
        if (! $this->option('sync')) {
            RefreshFarmImagery::dispatch($farm->id);

            continue;
        }
        try {
            $result = $refresher->refresh($farm);
            $this->info(__('messages.imagery_refreshed', ['farm' => $farm->name, 'scenes' => $result['scenes'] ?? 0, 'usable' => $result['usable'] ?? 0]));
        } catch (Throwable $e) {
            report($e);
            $this->warn("{$farm->name}: {$e->getMessage()}");
        }
    }
    if (! $this->option('sync')) {
        $this->info(__('messages.imagery_queued', ['farms' => $farms->count()]));
    }
})->purpose('Process new Sentinel-2 scenes for farms with the Satellite Imagery add-on');

Artisan::command('billing:check', function (BillingLifecycle $lifecycle) {
    $this->info(__('messages.billing_checked', $lifecycle->run()));
})->purpose('Free trials for new farms, reminders before the end date, grace period, then read-only');

Artisan::command('analytics:send-reports', function (ScheduledReports $reports) {
    $this->info(__('messages.reports_sent', ['count' => $reports->send()]));
})->purpose('Email the saved analytics reports that are due (weekly on Sundays, monthly on the first)');

Schedule::command('analytics:send-reports')->dailyAt('06:00')->withoutOverlapping();
Schedule::command('billing:check')->hourlyAt(3)->withoutOverlapping();
Schedule::command('weather:forecast')->hourlyAt(7)->withoutOverlapping();
Schedule::command('weather:history')->dailyAt('04:30')->withoutOverlapping();
Schedule::command('imagery:refresh')->dailyAt('05:15')->withoutOverlapping();

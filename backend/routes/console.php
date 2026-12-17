<?php

use App\Domains\Farms\Models\Farm;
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

Schedule::command('weather:forecast')->hourlyAt(7)->withoutOverlapping();
Schedule::command('weather:history')->dailyAt('04:30')->withoutOverlapping();

<?php

use App\Domains\Tasks\Services\TaskBoard;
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

<?php

namespace App\Domains\Tasks\Notifications;

use App\Domains\Tasks\Models\Task;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Traits\Localizable;

/** A worker was given a task. */
class TaskAssigned extends Notification implements ShouldQueue
{
    use Localizable, Queueable;

    public function __construct(public readonly string $taskId) {}

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(User $notifiable): array
    {
        return $this->withLocale($notifiable->preferredLocale(), function () {
            $task = Task::query()->withoutGlobalScopes()->findOrFail($this->taskId);
            $notification = PanelNotification::make()
                ->info()
                ->icon('heroicon-o-clipboard-document-check')
                ->title(__('notifications.task_assigned.title', ['title' => $task->title]))
                ->body($task->due_on ? __('notifications.task_assigned.due', ['date' => $task->due_on->translatedFormat('j F Y')]) : null);
            if ($task->farm_id) {
                $notification->actions([Action::make('open')->label(__('notifications.task_assigned.open'))->url(route('farms.map', $task->farm_id))->markAsRead()]);
            }

            return $notification->getDatabaseMessage();
        });
    }
}

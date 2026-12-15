<?php

namespace App\Domains\Health\Notifications;

use App\Domains\Farms\Models\Farm;
use App\Domains\Health\Models\HealthCase;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Traits\Localizable;

/** A doctor was given a case. */
class CaseAssigned extends Notification implements ShouldQueue
{
    use Localizable, Queueable;

    public function __construct(public readonly string $caseId) {}

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(User $notifiable): array
    {
        return $this->withLocale($notifiable->preferredLocale(), function () {
            $case = HealthCase::query()->withoutGlobalScopes()->findOrFail($this->caseId);
            $farm = Farm::query()->withoutGlobalScopes()->findOrFail($case->farm_id);

            return PanelNotification::make()
                ->warning()
                ->icon('heroicon-o-user-plus')
                ->title(__('notifications.case_assigned.title', ['number' => $case->reference(), 'farm' => $farm->name]))
                ->body(__('notifications.case_assigned.body', ['severity' => $case->severity->getLabel()]))
                ->actions([Action::make('open')->label(__('notifications.case_assigned.open'))->url(route('farms.cases.show', [$farm->id, $case->id]))->markAsRead()])
                ->getDatabaseMessage();
        });
    }
}

<?php

namespace App\Domains\Imagery\Notifications;

use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Imagery\Models\ImageryAlert;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Number;
use Illuminate\Support\Traits\Localizable;

/** The vegetation index of one or more areas fell well below its recent average. */
class ImageryAlertsRaised extends Notification implements ShouldQueue
{
    use Localizable, Queueable;

    /** @param  list<string>  $alertIds */
    public function __construct(public readonly string $farmId, public readonly array $alertIds) {}

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(User $notifiable): array
    {
        return $this->withLocale($notifiable->preferredLocale(), function () {
            $farm = Farm::query()->withoutGlobalScopes()->findOrFail($this->farmId);
            $alerts = ImageryAlert::query()->withoutGlobalScopes()->whereIn('id', $this->alertIds)->orderByDesc('drop_pct')->get();
            $units = LandUnit::query()->withoutGlobalScopes()->whereIn('id', $alerts->pluck('land_unit_id'))->pluck('name', 'id');

            $actions = [Action::make('open')->label(__('notifications.imagery_alert.open'))->url(route('farms.imagery', $farm->id))->markAsRead()];
            if ($alerts->count() === 1) {
                $actions[] = Action::make('case')->label(__('notifications.imagery_alert.open_case'))
                    ->url(route('farms.cases.create', ['farm' => $farm->id, 'land_unit_id' => $alerts->first()->land_unit_id]))->markAsRead();
            }

            return PanelNotification::make()
                ->warning()
                ->icon('heroicon-o-globe-europe-africa')
                ->title(__('notifications.imagery_alert.title', ['farm' => $farm->name, 'count' => $alerts->count()]))
                ->body($alerts->map(fn (ImageryAlert $a) => __('notifications.imagery_alert.line', [
                    'area' => $units->get($a->land_unit_id, '—'),
                    'index' => strtoupper($a->index),
                    'value' => Number::format($a->value, 2),
                    'baseline' => Number::format($a->baseline, 2),
                    'drop' => Number::format($a->drop_pct, 0),
                    'date' => $a->acquired_on->translatedFormat('j M'),
                ]))->implode("\n"))
                ->actions($actions)
                ->getDatabaseMessage();
        });
    }
}

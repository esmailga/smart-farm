<?php

namespace App\Domains\Calendar\Notifications;

use App\Domains\Calendar\Models\StageObservation;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Traits\Localizable;

/** A recorded growth stage is further ahead of or behind the crop calendar than the organization allows. */
class StageOffCalendar extends Notification implements ShouldQueue
{
    use Localizable, Queueable;

    public function __construct(public readonly string $observationId) {}

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(User $notifiable): array
    {
        return $this->withLocale($notifiable->preferredLocale(), function () {
            $observation = StageObservation::query()->withoutGlobalScopes()
                ->with(['stage', 'farm' => fn ($q) => $q->withoutGlobalScopes(), 'landUnit' => fn ($q) => $q->withoutGlobalScopes()])
                ->findOrFail($this->observationId);
            $crops = app(CropCatalogue::class)->byId($observation->organization_id);
            $crop = $crops[$observation->crop_id] ?? null;
            $variety = collect($crop['varieties'] ?? [])->firstWhere('id', $observation->crop_variety_id);
            $what = trim(($crop['name'] ?? '').($variety ? ' · '.$variety['name'] : ''));
            $where = $observation->landUnit?->name ?? trans_choice('notifications.stage_off.plants', $observation->plant_count, ['count' => $observation->plant_count]);
            $days = abs((int) $observation->deviation_days);

            return PanelNotification::make()
                ->warning()
                ->icon('heroicon-o-calendar-days')
                ->title(__($observation->deviation_days < 0 ? 'notifications.stage_off.title_ahead' : 'notifications.stage_off.title_behind', ['crop' => $what, 'days' => $days]))
                ->body(__('notifications.stage_off.body', [
                    'stage' => $observation->stage->name,
                    'place' => "{$observation->farm->name} · {$where}",
                    'date' => $observation->observed_on->translatedFormat('j F Y'),
                    'from' => $observation->expected_from?->translatedFormat('j F'),
                    'to' => $observation->expected_to?->translatedFormat('j F'),
                ]))
                ->actions([Action::make('map')->label(__('notifications.stage_off.open'))->url(route('farms.map', $observation->farm_id))->markAsRead()])
                ->getDatabaseMessage();
        });
    }
}

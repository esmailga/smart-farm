<?php

namespace App\Domains\Weather\Notifications;

use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use App\Domains\Weather\Models\WeatherAlert;
use App\Domains\Weather\Support\WeatherText;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Traits\Localizable;

/** Frost, heat, wind, heavy rain or a disease-risk spell is coming to a farm the person looks after. */
class WeatherAlertsRaised extends Notification implements ShouldQueue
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
            $alerts = WeatherAlert::query()->withoutGlobalScopes()->whereIn('id', $this->alertIds)->orderBy('starts_at')->get();
            $crops = app(CropCatalogue::class)->byId($farm->organization_id);
            $kinds = $alerts->map(fn (WeatherAlert $a) => $a->kind->getLabel())->unique()->implode(__('notifications.list_separator'));

            return PanelNotification::make()
                ->warning()
                ->icon('heroicon-o-cloud')
                ->title(__('notifications.weather_alert.title', ['farm' => $farm->name, 'kinds' => $kinds]))
                ->body($alerts->map(fn (WeatherAlert $a) => WeatherText::alert($a, $crops->get((string) $a->crop_id)['name'] ?? null, $farm->timezone))->implode("\n"))
                ->actions([Action::make('open')->label(__('notifications.weather_alert.open'))->url(route('farms.weather', $farm->id))->markAsRead()])
                ->getDatabaseMessage();
        });
    }
}

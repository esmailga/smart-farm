<?php

namespace App\Domains\Equipment\Notifications;

use App\Domains\Equipment\Models\Equipment;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Org\Resources\EquipmentResource;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Traits\Localizable;

/** A machine has reached (or is close to) the engine hours of its next service. */
class ServiceDue extends Notification implements ShouldQueue
{
    use Localizable, Queueable;

    public function __construct(
        public readonly string $equipmentId,
        public readonly float $currentHours,
        public readonly float $dueAtHours,
    ) {}

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return $notifiable->email ? ['database', 'mail'] : ['database'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        [$equipment, $organization] = $this->load();

        return (new MailMessage)
            ->subject($this->title($equipment))
            ->greeting(__('notifications.greeting', ['name' => $notifiable->name]))
            ->line($this->body($equipment, $organization))
            ->action(__('notifications.service_due.open'), $this->url($equipment, $organization));
    }

    /** @return array<string, mixed> */
    public function toDatabase(User $notifiable): array
    {
        return $this->withLocale($notifiable->preferredLocale(), function () {
            [$equipment, $organization] = $this->load();

            return PanelNotification::make()
                ->warning()
                ->icon('heroicon-o-wrench-screwdriver')
                ->title($this->title($equipment))
                ->body($this->body($equipment, $organization))
                ->actions([Action::make('open')->label(__('notifications.service_due.open'))->url($this->url($equipment, $organization))->markAsRead()])
                ->getDatabaseMessage();
        });
    }

    /** @return array{Equipment, Organization} */
    private function load(): array
    {
        $equipment = Equipment::query()->withoutGlobalScopes()->with(['farm' => fn ($q) => $q->withoutGlobalScopes()])->findOrFail($this->equipmentId);

        return [$equipment, Organization::query()->findOrFail($equipment->organization_id)];
    }

    private function title(Equipment $equipment): string
    {
        return $this->currentHours >= $this->dueAtHours
            ? __('notifications.service_due.title_overdue', ['name' => $equipment->name])
            : __('notifications.service_due.title', ['name' => $equipment->name]);
    }

    private function body(Equipment $equipment, Organization $organization): string
    {
        return __('notifications.service_due.body', [
            'hours' => $this->hours($this->currentHours),
            'due' => $this->hours($this->dueAtHours),
            'place' => $equipment->farm ? "{$equipment->farm->name} · {$organization->name}" : $organization->name,
        ]);
    }

    private function hours(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
    }

    private function url(Equipment $equipment, Organization $organization): string
    {
        return EquipmentResource::getUrl('view', ['record' => $equipment, 'tenant' => $organization], panel: 'org');
    }
}

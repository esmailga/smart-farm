<?php

namespace App\Domains\Blueprints\Notifications;

use App\Domains\Blueprints\Models\BlueprintLink;
use App\Domains\Blueprints\Services\BlueprintNames;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Org\Resources\BlueprintUpdateResource;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Traits\Localizable;

/** The platform changed something a client has its own copy of; nothing changed in the copy yet. */
class BlueprintChanged extends Notification implements ShouldQueue
{
    use Localizable, Queueable;

    /** @param list<string> $linkIds the client's copies this person can edit */
    public function __construct(public readonly string $organizationId, public readonly array $linkIds) {}

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return $notifiable->email ? ['database', 'mail'] : ['database'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        [$links, $organization] = $this->load();

        return (new MailMessage)
            ->subject($this->title($links))
            ->greeting(__('notifications.greeting', ['name' => $notifiable->name]))
            ->line($this->body($links, $organization))
            ->action(__('notifications.blueprint_changed.open'), $this->url($links, $organization));
    }

    /** @return array<string, mixed> */
    public function toDatabase(User $notifiable): array
    {
        return $this->withLocale($notifiable->preferredLocale(), function (): array {
            [$links, $organization] = $this->load();

            return PanelNotification::make()
                ->info()
                ->icon('heroicon-o-arrow-path-rounded-square')
                ->title($this->title($links))
                ->body($this->body($links, $organization))
                ->actions([Action::make('open')->label(__('notifications.blueprint_changed.open'))->url($this->url($links, $organization))->markAsRead()])
                ->getDatabaseMessage();
        });
    }

    /** @return array{Collection<int, BlueprintLink>, Organization} */
    private function load(): array
    {
        return [
            BlueprintLink::query()->withoutGlobalScopes()->with('farm')->whereKey($this->linkIds)->get(),
            Organization::query()->findOrFail($this->organizationId),
        ];
    }

    /** @param Collection<int, BlueprintLink> $links */
    private function title(Collection $links): string
    {
        $link = $links->first();

        return __('notifications.blueprint_changed.title', [
            'kind' => $link?->kind->getLabel() ?? '', 'name' => $link ? app(BlueprintNames::class)->source($link) : '',
        ]);
    }

    /** @param Collection<int, BlueprintLink> $links */
    private function body(Collection $links, Organization $organization): string
    {
        $places = $links->map(fn (BlueprintLink $link) => $link->farm?->name)->filter()->unique()->values();

        return __('notifications.blueprint_changed.body', [
            'place' => $places->isEmpty() ? $organization->name : $places->implode(' · ').' · '.$organization->name,
            'count' => $links->sum('pending_count'),
        ]);
    }

    /** @param Collection<int, BlueprintLink> $links */
    private function url(Collection $links, Organization $organization): string
    {
        return $links->count() === 1
            ? BlueprintUpdateResource::getUrl('review', ['record' => $links->first(), 'tenant' => $organization], panel: 'org')
            : BlueprintUpdateResource::getUrl('index', ['tenant' => $organization], panel: 'org');
    }
}

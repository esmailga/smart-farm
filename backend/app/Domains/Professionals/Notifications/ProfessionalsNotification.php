<?php

namespace App\Domains\Professionals\Notifications;

use App\Domains\Access\Services\AccessManager;
use App\Domains\Professionals\Models\ProfessionalRequest;
use App\Domains\Professionals\Models\VettedProfessional;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Traits\Localizable;

/**
 * News about doctor and engineer requests and vetted professionals, to the bell in the panel
 * and by email (platform admins get the bell only), in each person's language.
 *
 * Events: submitted, replacement_requested, release_requested (to platform admins);
 * assigned, declined, released (to the organization and the professional); withdrawn (owners);
 * needs_add_on_doctor / needs_add_on_engineer (owners: a member wanted to request one, but no
 * farm has a package or add-on that includes it).
 */
class ProfessionalsNotification extends Notification implements ShouldQueue
{
    use Localizable, Queueable;

    public function __construct(
        public readonly string $event,
        public readonly ?string $requestId = null,
        public readonly ?string $professionalId = null,
        public readonly ?string $organizationId = null,
        public readonly ?string $askedBy = null,
    ) {}

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return $notifiable->is_platform_admin && in_array($this->event, ['submitted', 'replacement_requested', 'release_requested'], true)
            ? ['database'] : ['database', 'mail'];
    }

    /** @return array{title: string, body: string|null, url: string|null, status: string} */
    private function content(User $notifiable): array
    {
        $request = $this->requestId ? ProfessionalRequest::query()->withoutGlobalScopes()->find($this->requestId) : null;
        $professional = VettedProfessional::query()->with('user')->find($this->professionalId ?? $request?->vetted_professional_id);
        $organization = Organization::query()->find($this->organizationId ?? $request?->organization_id);
        $params = [
            'organization' => $organization?->name,
            'type' => $request?->type->getLabel() ?? $professional?->type->getLabel(),
            'name' => $professional?->user->name,
            'farms' => $request ? $request->farms()->pluck('name')->join(', ') : null,
            'member' => $this->askedBy ? User::query()->find($this->askedBy)?->name : null,
        ];
        $isProfessional = $professional !== null && $professional->user_id === $notifiable->id;
        $key = match (true) {
            $this->event === 'assigned' && $isProfessional => 'assigned_to_you',
            $this->event === 'released' && $isProfessional => 'released_you',
            default => $this->event,
        };
        $adminUrl = url('/admin/professional-requests');
        $orgUrl = $organization && app(AccessManager::class)->opensPanel($notifiable, $organization) ? url("/org/{$organization->slug}/professional-requests") : null;
        $workspaceUrl = $organization && $professional ? url('/'.($professional->type->value === 'agri_doctor' ? 'doctor' : 'engineer')."/{$organization->slug}") : null;

        return [
            'status' => match ($this->event) {
                'assigned' => 'success',
                'declined', 'withdrawn', 'needs_add_on_doctor', 'needs_add_on_engineer' => 'warning',
                default => 'info',
            },
            'title' => __("notifications.professionals.{$key}", $params),
            'body' => match ($this->event) {
                'declined' => $request?->platform_note,
                'replacement_requested', 'release_requested' => $request?->owner_note,
                'submitted' => $request ? $request->urgency->getLabel().' · '.$params['farms'] : null,
                default => null,
            },
            'url' => match (true) {
                $notifiable->is_platform_admin && in_array($this->event, ['submitted', 'replacement_requested', 'release_requested'], true) => $adminUrl,
                $key === 'assigned_to_you' => $workspaceUrl,
                $key === 'released_you' => null,
                str_starts_with($this->event, 'needs_add_on_') && $organization !== null => url("/org/{$organization->slug}/billing?need=agri_".substr($this->event, 13).'#plans'),
                default => $orgUrl,
            },
        ];
    }

    /** @return array<string, mixed> */
    public function toDatabase(User $notifiable): array
    {
        return $this->withLocale($notifiable->preferredLocale(), function () use ($notifiable) {
            $content = $this->content($notifiable);
            $notification = PanelNotification::make()->status($content['status'])->icon('heroicon-o-user-plus')
                ->title($content['title'])->body($content['body']);
            if ($content['url']) {
                $notification->actions([Action::make('open')->label(__('notifications.professionals.open'))->url($content['url'])->markAsRead()]);
            }

            return $notification->getDatabaseMessage();
        });
    }

    public function toMail(User $notifiable): MailMessage
    {
        return $this->withLocale($notifiable->preferredLocale(), function () use ($notifiable) {
            $content = $this->content($notifiable);
            $mail = (new MailMessage)->subject($content['title'])
                ->greeting(__('notifications.greeting', ['name' => $notifiable->name]))
                ->line($content['title']);
            if ($content['body']) {
                $mail->line($content['body']);
            }
            if ($content['url']) {
                $mail->action(__('notifications.professionals.open'), $content['url']);
            }

            return $mail;
        });
    }
}

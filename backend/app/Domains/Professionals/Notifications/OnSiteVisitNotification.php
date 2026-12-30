<?php

namespace App\Domains\Professionals\Notifications;

use App\Domains\Access\Services\AccessManager;
use App\Domains\Professionals\Models\OnSiteVisitRequest;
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
 * Notifications for physical on-site visit requests: database bell + email in each person's locale.
 */
class OnSiteVisitNotification extends Notification implements ShouldQueue
{
    use Localizable, Queueable;

    public function __construct(
        public readonly string $event,
        public readonly ?string $visitId = null,
        public readonly ?string $professionalId = null,
        public readonly ?string $organizationId = null,
        public readonly ?string $askedBy = null,
    ) {}

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return $notifiable->is_platform_admin && in_array($this->event, ['submitted', 'cancelled'], true)
            ? ['database']
            : ['database', 'mail'];
    }

    /** @return array{title: string, body: string|null, url: string|null, status: string} */
    private function content(User $notifiable): array
    {
        $visit = $this->visitId ? OnSiteVisitRequest::query()->withoutGlobalScopes()->with(['farm', 'professional.user'])->find($this->visitId) : null;
        $professional = $this->professionalId
            ? VettedProfessional::query()->with('user')->find($this->professionalId)
            : $visit?->professional;
        $organization = Organization::query()->find($this->organizationId ?? $visit?->organization_id);

        $tz = $visit?->farm?->timezone ?: ($organization?->timezone ?? config('app.timezone'));
        $scheduledText = $visit?->scheduled_for?->copy()->setTimezone($tz)->format('Y-m-d H:i');
        $preferredText = $visit?->preferred_date?->format('Y-m-d');

        $params = [
            'organization' => $organization?->name,
            'farm' => $visit?->farm?->name,
            'type' => $visit?->type->getLabel() ?? $professional?->type->getLabel(),
            'name' => $professional?->user?->name,
            'date' => $scheduledText ?? $preferredText,
            'member' => $this->askedBy ? User::query()->find($this->askedBy)?->name : null,
        ];

        $isProfessional = $professional !== null && $professional->user_id === $notifiable->id;
        $key = match (true) {
            in_array($this->event, ['scheduled', 'rescheduled'], true) && $isProfessional => "{$this->event}_for_you",
            default => $this->event,
        };

        $adminUrl = url('/admin/on-site-visits');
        $orgUrl = $organization && app(AccessManager::class)->opensPanel($notifiable, $organization)
            ? url("/org/{$organization->slug}/on-site-visits")
            : null;
        $workspaceUrl = $organization && $professional && $notifiable->canAccessTenant($organization)
            ? url('/'.($professional->type->value === 'agri_doctor' ? 'doctor' : 'engineer')."/{$organization->slug}/on-site-visits")
            : null;

        $body = match ($this->event) {
            'submitted' => $visit ? implode(' · ', array_filter([
                $visit->urgency->getLabel(),
                $visit->farm?->name,
                $preferredText,
                $visit->preferred_time->getLabel(),
            ])) : null,
            'scheduled', 'rescheduled' => implode(' · ', array_filter([
                $scheduledText,
                $visit?->farm?->name,
                $isProfessional && $visit?->contact_phone ? trim(($visit->contact_name ? $visit->contact_name.' ' : '').$visit->contact_phone) : null,
                $visit?->platform_note,
            ])) ?: null,
            'completed' => $visit?->visit_summary,
            'declined' => $visit?->platform_note,
            'cancelled' => $visit?->org_note,
            default => null,
        };

        return [
            'status' => match ($this->event) {
                'scheduled', 'completed' => 'success',
                'declined', 'cancelled', 'reassigned_away', 'needs_add_on_doctor', 'needs_add_on_engineer' => 'warning',
                default => 'info',
            },
            'title' => __("notifications.on_site_visits.{$key}", $params),
            'body' => $body,
            'url' => match (true) {
                $notifiable->is_platform_admin && in_array($this->event, ['submitted', 'cancelled'], true) => $adminUrl,
                $isProfessional && in_array($this->event, ['scheduled', 'rescheduled'], true) => $workspaceUrl,
                $this->event === 'reassigned_away' => null,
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
            $notification = PanelNotification::make()
                ->status($content['status'])
                ->icon('heroicon-o-map-pin')
                ->title($content['title'])
                ->body($content['body']);
            if ($content['url']) {
                $notification->actions([
                    Action::make('open')->label(__('notifications.on_site_visits.open'))->url($content['url'])->markAsRead(),
                ]);
            }

            return $notification->getDatabaseMessage();
        });
    }

    public function toMail(User $notifiable): MailMessage
    {
        return $this->withLocale($notifiable->preferredLocale(), function () use ($notifiable) {
            $content = $this->content($notifiable);
            $mail = (new MailMessage)
                ->subject($content['title'])
                ->greeting(__('notifications.greeting', ['name' => $notifiable->name]))
                ->line($content['title']);
            if ($content['body']) {
                $mail->line($content['body']);
            }
            if ($content['url']) {
                $mail->action(__('notifications.on_site_visits.open'), $content['url']);
            }

            return $mail;
        });
    }
}

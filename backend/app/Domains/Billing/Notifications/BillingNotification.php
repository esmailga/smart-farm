<?php

namespace App\Domains\Billing\Notifications;

use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Traits\Localizable;

/**
 * Billing messages go to the bell in the panel and by email, in each person's language.
 */
abstract class BillingNotification extends Notification implements ShouldQueue
{
    use Localizable, Queueable;

    /** @return array{title: string, body: string|null, url: string|null, action: string|null, status: string} */
    abstract protected function content(User $notifiable): array;

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['database', 'mail'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(User $notifiable): array
    {
        return $this->withLocale($notifiable->preferredLocale(), function () use ($notifiable) {
            $content = $this->content($notifiable);
            $notification = PanelNotification::make()
                ->status($content['status'])
                ->icon('heroicon-o-banknotes')
                ->title($content['title'])
                ->body($content['body']);
            if ($content['url']) {
                $notification->actions([Action::make('open')->label($content['action'] ?? __('billing.open_billing'))->url($content['url'])->markAsRead()]);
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
                $mail->action($content['action'] ?? __('billing.open_billing'), $content['url']);
            }

            return $mail;
        });
    }
}

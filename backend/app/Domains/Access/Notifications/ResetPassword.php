<?php

namespace App\Domains\Access\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The link to choose a new password. Encrypted in the queue, because the link opens the account. */
class ResetPassword extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $token) {}

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('notifications.reset_password.title'))
            ->greeting(__('notifications.greeting', ['name' => $notifiable->name]))
            ->line(__('notifications.reset_password.body'))
            ->action(__('notifications.reset_password.open'), $this->url($notifiable))
            ->line(__('notifications.reset_password.expires', ['minutes' => (int) config('auth.passwords.users.expire')]))
            ->line(__('notifications.reset_password.ignore'));
    }

    public function url(User $notifiable): string
    {
        return route('password.reset', ['token' => $this->token, 'email' => $notifiable->getEmailForPasswordReset(), 'lang' => $notifiable->preferredLocale()]);
    }
}

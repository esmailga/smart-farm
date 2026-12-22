<?php

namespace App\Support\Uploads;

use App\Filament\Admin\Resources\ImageUploadResource;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Traits\Localizable;

/** Platform admins: a picture was uploaded that is already used somewhere else. */
class ImageReused extends Notification implements ShouldQueue
{
    use Localizable, Queueable;

    public function __construct(public readonly string $uploadId)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(User $notifiable): array
    {
        return $this->withLocale($notifiable->preferredLocale(), function () {
            $upload = ImageUpload::query()->with(['user', 'organization', 'farm', 'repeats.organization', 'repeats.farm'])->findOrFail($this->uploadId);

            return PanelNotification::make()->warning()->icon('heroicon-o-photo')
                ->title(__('uploads.reused_title', ['user' => $upload->user?->name ?? '—']))
                ->body(__('uploads.reused_body', ['now' => $upload->summary(), 'before' => $upload->repeats?->summary() ?? '—']))
                ->actions([Action::make('open')->label(__('uploads.compare'))->url(ImageUploadResource::getUrl('index', panel: 'admin'))->markAsRead()])
                ->getDatabaseMessage();
        });
    }
}

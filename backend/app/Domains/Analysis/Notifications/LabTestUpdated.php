<?php

namespace App\Domains\Analysis\Notifications;

use App\Domains\Access\Services\AccessManager;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Org\Resources\LabTestResource;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Traits\Localizable;

/** A soil, water or leaf test was asked for, sampled, got its results or its advice. */
class LabTestUpdated extends Notification implements ShouldQueue
{
    use Localizable, Queueable;

    /** @param 'requested'|'sampled'|'results'|'advice' $event */
    public function __construct(public readonly string $testId, public readonly string $event)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return LabTest::query()->withoutGlobalScopes()->whereNull('deleted_at')->whereKey($this->testId)->exists() ? ['database'] : [];
    }

    /** @return array<string, mixed> */
    public function toDatabase(User $notifiable): array
    {
        return $this->withLocale($notifiable->preferredLocale(), function () use ($notifiable) {
            $test = LabTest::query()->withoutGlobalScopes()->with(['landUnit', 'source'])->findOrFail($this->testId);
            $farm = Farm::query()->withoutGlobalScopes()->findOrFail($test->farm_id);

            $url = $this->url($notifiable, $test, $farm);

            return PanelNotification::make()
                ->info()
                ->icon('heroicon-o-beaker')
                ->title(__("notifications.lab_test.{$this->event}", ['kind' => $test->kind->getLabel(), 'place' => $test->place()]))
                ->body(__('notifications.lab_test.'.($this->event === 'requested' ? 'assign' : 'farm'), ['farm' => $farm->name]))
                ->actions($url === null ? [] : [Action::make('open')->label(__('notifications.lab_test.open'))->url($url)->markAsRead()])
                ->getDatabaseMessage();
        });
    }

    /** Doctors and engineers open the test in their own panel, everyone else in the organization's, if they may open it. */
    private function url(User $user, LabTest $test, Farm $farm): ?string
    {
        $has = fn (FeatureCode $feature) => app(Entitlements::class)->enabled($farm, $feature);
        $panel = match (true) {
            $has(FeatureCode::AgriDoctor) && $user->doctorOrganizations()->contains('id', $farm->organization_id) => 'doctor',
            $has(FeatureCode::AgriEngineer) && $user->engineerOrganizations()->contains('id', $farm->organization_id) => 'engineer',
            default => 'org',
        };

        $organization = Organization::query()->findOrFail($farm->organization_id);
        if ($panel === 'org' && ! app(AccessManager::class)->opensPanel($user, $organization)) {
            return null;
        }

        return LabTestResource::getUrl('view', ['record' => $test->id, 'tenant' => $organization], panel: $panel);
    }
}

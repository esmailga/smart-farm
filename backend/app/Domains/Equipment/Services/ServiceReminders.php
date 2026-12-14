<?php

namespace App\Domains\Equipment\Services;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Equipment\Models\Equipment;
use App\Domains\Equipment\Notifications\ServiceDue;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tasks\Services\TaskBoard;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

/**
 * Sends one reminder per service point: when a machine's engine hours come within
 * remind_before_hours of its next service, the members who manage equipment (and can
 * see the machine's farm) are told in the panel and by email.
 */
class ServiceReminders
{
    public function __construct(private readonly AccessManager $access) {}

    public function check(Equipment $equipment): bool
    {
        if (! $equipment->needsServiceReminder()) {
            return false;
        }
        $due = (float) $equipment->nextServiceAt();
        $recipients = $this->recipients($equipment);

        $equipment->forceFill(['reminded_for_hours' => $due])->saveQuietly();
        app(TaskBoard::class)->forEquipmentService($equipment, $due);
        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, new ServiceDue($equipment->id, (float) $equipment->current_hours, $due));
        }

        return true;
    }

    /** @return Collection<int, User> */
    public function recipients(Equipment $equipment): Collection
    {
        /** @var Organization $organization */
        $organization = Organization::query()->findOrFail($equipment->organization_id);
        $farm = $equipment->farm_id ? Farm::query()->withoutGlobalScopes()->find($equipment->farm_id) : null;

        return $organization->users()->where('users.is_active', true)->get()
            ->filter(fn (User $user) => $this->access->can($user, $organization, Permission::EquipmentManage)
                && ($farm === null || $this->access->canAccessFarm($user, $farm)))
            ->values();
    }
}

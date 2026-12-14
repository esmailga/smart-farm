<?php

namespace App\Domains\Calendar\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\Role;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Calendar\Models\CropCalendar;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;

/**
 * Everyone in an organization can read the calendars. Organization calendars are set by
 * its owners; a farm's own calendar by those who manage that farm
 * (owners and farm managers). Platform calendars only by platform admins.
 */
class CropCalendarPolicy
{
    public function __construct(private readonly AccessManager $access) {}

    public function before(User $user): ?bool
    {
        return $user->is_platform_admin ? true : null;
    }

    public function viewAny(User $user): bool
    {
        return $this->can($user, Permission::FarmsView);
    }

    public function view(User $user, CropCalendar $calendar): bool
    {
        return ($calendar->organization_id === null || $calendar->organization_id === tenant()?->getTenantKey()) && $this->can($user, Permission::FarmsView);
    }

    public function create(User $user): bool
    {
        return $this->can($user, Permission::CatalogueManage) || $this->can($user, Permission::FarmsManage);
    }

    public function update(User $user, CropCalendar $calendar): bool
    {
        $organization = tenant();
        if (! $organization instanceof Organization || $calendar->organization_id !== $organization->getKey()) {
            return false;
        }
        if ($calendar->farm_id === null) {
            return $this->access->inOrganization($organization, fn () => $user->hasRole(Role::OrgOwner->value), $user);
        }
        $farm = Farm::query()->withoutGlobalScopes()->find($calendar->farm_id);

        return $farm !== null && $this->can($user, Permission::FarmsManage) && $this->access->canAccessFarm($user, $farm);
    }

    public function delete(User $user, CropCalendar $calendar): bool
    {
        return $this->update($user, $calendar);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    private function can(User $user, Permission $permission): bool
    {
        $organization = tenant();

        return $organization instanceof Organization && $this->access->can($user, $organization, $permission);
    }
}

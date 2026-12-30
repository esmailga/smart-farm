<?php

namespace App\Domains\Professionals\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Professionals\Models\OnSiteVisitRequest;
use App\Domains\Professionals\Services\OnSiteVisits;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;

/**
 * On-site visit requests: seen by organization members who may request visits (or manage members),
 * as well as platform-provided professionals assigned to visits in that organization.
 */
class OnSiteVisitRequestPolicy
{
    public function __construct(private readonly AccessManager $access) {}

    public function before(User $user): ?bool
    {
        return $user->is_platform_admin ? true : null;
    }

    public function viewAny(User $user): bool
    {
        $organization = tenant();
        if (! $organization instanceof Organization) {
            return false;
        }

        foreach ([Permission::RequestDoctorVisit, Permission::RequestEngineerVisit, Permission::MembersManage] as $permission) {
            if ($this->access->can($user, $organization, $permission)) {
                return true;
            }
        }

        // Platform-provided doctors/engineers working in this organization can view visits assigned to them.
        return $this->access->providedAs($user, $organization) !== null;
    }

    public function view(User $user, OnSiteVisitRequest $visit): bool
    {
        if ($visit->requested_by === $user->id) {
            return true;
        }

        if ($visit->professional?->user_id === $user->id) {
            return true;
        }

        return app(OnSiteVisits::class)->canFollowUp($user, $visit);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, OnSiteVisitRequest $visit): bool
    {
        return false;
    }

    public function delete(User $user, OnSiteVisitRequest $visit): bool
    {
        return false;
    }
}

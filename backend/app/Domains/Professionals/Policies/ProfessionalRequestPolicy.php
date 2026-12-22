<?php

namespace App\Domains\Professionals\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Professionals\Models\ProfessionalRequest;
use App\Domains\Professionals\Services\Professionals;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;

/**
 * Requests for a doctor or engineer: seen by members who may request either kind (and the
 * owner); new ones are made through the request buttons, and only the platform admin
 * assigns, declines or releases.
 */
class ProfessionalRequestPolicy
{
    public function __construct(private readonly AccessManager $access) {}

    public function before(User $user): ?bool
    {
        return $user->is_platform_admin ? true : null;
    }

    public function viewAny(User $user): bool
    {
        $organization = tenant();

        return $organization instanceof Organization && $this->mayRequest($user, $organization);
    }

    public function view(User $user, ProfessionalRequest $request): bool
    {
        return app(Professionals::class)->canFollowUp($user, $request);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, ProfessionalRequest $request): bool
    {
        return false;
    }

    public function delete(User $user, ProfessionalRequest $request): bool
    {
        return false;
    }

    private function mayRequest(User $user, Organization $organization): bool
    {
        foreach ([Permission::RequestDoctor, Permission::RequestEngineer, Permission::MembersManage] as $permission) {
            if ($this->access->can($user, $organization, $permission)) {
                return true;
            }
        }

        return false;
    }
}

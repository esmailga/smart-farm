<?php

namespace App\Domains\Analysis\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;

/**
 * Soil, water and leaf tests on the farms a member can open. Recording a sample, entering
 * its results and reviewing them are separate permissions, so the owner decides who does what.
 */
class LabTestPolicy
{
    public function __construct(private readonly AccessManager $access) {}

    public function before(User $user): ?bool
    {
        return $user->is_platform_admin ? true : null;
    }

    public function viewAny(User $user): bool
    {
        return $this->can($user, Permission::LabTestsView);
    }

    public function view(User $user, LabTest $test): bool
    {
        return $this->onFarm($user, $test, Permission::LabTestsView);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user) && ($this->can($user, Permission::LabTestsCollect) || $this->can($user, Permission::LabTestsManage));
    }

    /** Take the sample of a test that was asked for: people given its task, and those who see the farm's tests. */
    public function collect(User $user, LabTest $test): bool
    {
        return $test->sampled_on === null && $this->viewSample($user, $test)
            && ($this->onFarm($user, $test, Permission::LabTestsCollect) || $this->onFarm($user, $test, Permission::LabTestsManage));
    }

    /** Open the sampling page. A worker sees only the samples they were given, never the results. */
    public function viewSample(User $user, LabTest $test): bool
    {
        return $this->view($user, $test) || ($this->onFarm($user, $test, Permission::LabTestsCollect)
            && Task::query()->where('lab_test_id', $test->id)->whereHas('assignees', fn ($q) => $q->where('user_id', $user->id))->exists());
    }

    /** Change the sample, enter or correct results, add files. */
    public function update(User $user, LabTest $test): bool
    {
        return $this->view($user, $test) && $this->onFarm($user, $test, Permission::LabTestsManage);
    }

    public function delete(User $user, LabTest $test): bool
    {
        return $this->update($user, $test);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    /** Write the advice, once there is something to read. */
    public function review(User $user, LabTest $test): bool
    {
        return $this->view($user, $test) && $test->results()->exists() && $this->onFarm($user, $test, Permission::LabTestsReview);
    }

    public function viewFarm(User $user, Farm $farm): bool
    {
        return $this->access->canOnFarm($user, $farm, Permission::LabTestsView);
    }

    /** Record a sample taken on this farm. */
    public function collectOnFarm(User $user, Farm $farm): bool
    {
        return $this->access->canOnFarm($user, $farm, Permission::LabTestsCollect) || $this->enterOnFarm($user, $farm);
    }

    /** Enter results of samples from this farm. */
    public function enterOnFarm(User $user, Farm $farm): bool
    {
        return $this->access->canOnFarm($user, $farm, Permission::LabTestsManage);
    }

    private function onFarm(User $user, LabTest $test, Permission $permission): bool
    {
        $farm = Farm::query()->withoutGlobalScopes()->find($test->farm_id);

        return $farm !== null && (! tenancy()->initialized || tenant()->getTenantKey() === $farm->organization_id)
            && $this->access->canOnFarm($user, $farm, $permission);
    }

    private function can(User $user, Permission $permission): bool
    {
        $organization = tenant();

        return $organization instanceof Organization && $this->access->can($user, $organization, $permission);
    }
}

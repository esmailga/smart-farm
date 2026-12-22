<?php

namespace App\Domains\Tasks\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tasks\Enums\TaskSource;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Services\TaskBoard;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;

/**
 * Owners, farm managers, supervisors (and others with tasks.manage) create and assign tasks on
 * the farms they can see. Workers see and finish the tasks given to them, and create their own
 * when their farm (or their own setting) allows it.
 */
class TaskPolicy
{
    public function __construct(private readonly AccessManager $access) {}

    public function before(User $user): ?bool
    {
        return $user->is_platform_admin ? true : null;
    }

    public function viewAny(User $user): bool
    {
        return $this->can($user, Permission::TasksView) && $this->can($user, Permission::TasksManage);
    }

    public function view(User $user, Task $task): bool
    {
        $organization = Organization::query()->find($task->organization_id);
        if ($organization === null || ! $this->access->can($user, $organization, Permission::TasksView)) {
            return false;
        }

        return $this->manages($user, $task) || $task->assignees()->where('user_id', $user->id)->exists();
    }

    /** See the farm's tasks (one's own, or all of them for those who manage tasks). */
    public function viewFarm(User $user, Farm $farm): bool
    {
        return $this->access->canOnFarm($user, $farm, Permission::TasksView);
    }

    public function create(User $user): bool
    {
        return $this->can($user, Permission::TasksManage);
    }

    /** Create and assign tasks on this farm. */
    public function manageFarm(User $user, Farm $farm): bool
    {
        return $this->access->canOnFarm($user, $farm, Permission::TasksManage);
    }

    /** Create a task for themselves on this farm. */
    public function createOwn(User $user, Farm $farm): bool
    {
        return $this->access->canOnFarm($user, $farm, Permission::TasksExecute) && app(TaskBoard::class)->canCreateOwn($user, $farm);
    }

    public function update(User $user, Task $task): bool
    {
        return $this->manages($user, $task)
            || ($task->source === TaskSource::Worker && $task->created_by === $user->id && $task->status === TaskStatus::Open);
    }

    public function delete(User $user, Task $task): bool
    {
        return $this->update($user, $task);
    }

    public function complete(User $user, Task $task): bool
    {
        if ($task->status !== TaskStatus::Open) {
            return false;
        }
        if ($task->assignees()->where('user_id', $user->id)->exists()) {
            return true;
        }

        return $this->manages($user, $task) && ! $task->assignees()->exists();
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    private function manages(User $user, Task $task): bool
    {
        $organization = Organization::query()->find($task->organization_id);
        if ($organization === null || ! $this->access->can($user, $organization, Permission::TasksManage)) {
            return false;
        }
        $farm = $task->farm_id ? Farm::query()->withoutGlobalScopes()->find($task->farm_id) : null;

        return $farm === null || $this->access->canOnFarm($user, $farm, Permission::TasksManage);
    }

    private function can(User $user, Permission $permission): bool
    {
        $organization = tenant();

        return $organization instanceof Organization && $this->access->can($user, $organization, $permission);
    }
}

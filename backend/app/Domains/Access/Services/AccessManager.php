<?php

namespace App\Domains\Access\Services;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\PermissionEffect;
use App\Domains\Access\Enums\PermissionScope;
use App\Domains\Access\Enums\Role;
use App\Domains\Access\Models\MembershipPermission;
use App\Domains\Farms\Models\Farm;
use App\Domains\Professionals\Models\VettedProfessional;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\Models\Role as RoleModel;
use Spatie\Permission\PermissionRegistrar;

/**
 * Central place for role/permission questions, always evaluated inside one organization.
 * A member's permissions are their role's, plus the ones the owner added to them and minus
 * the ones the owner removed (membership_permissions). For a doctor or engineer the platform
 * provided, the result is then capped by the platform's limit for that person.
 */
class AccessManager
{
    public function __construct(private readonly PermissionRegistrar $registrar, private readonly AccessMemory $memory) {}

    /** Creates / updates the global role and permission definitions. Idempotent. */
    public function syncDefinitions(): void
    {
        $this->registrar->forgetCachedPermissions();
        $previousTeam = $this->registrar->getPermissionsTeamId();
        $this->registrar->setPermissionsTeamId(null);

        foreach (Permission::cases() as $permission) {
            PermissionModel::findOrCreate($permission->value, 'web');
        }

        foreach (Role::cases() as $role) {
            /** @var RoleModel $model */
            $model = RoleModel::query()->firstOrCreate(
                ['name' => $role->value, 'guard_name' => 'web', 'organization_id' => null],
            );
            $model->syncPermissions(array_map(fn (Permission $p) => $p->value, $role->permissions()));
        }

        $this->registrar->setPermissionsTeamId($previousTeam);
        $this->registrar->forgetCachedPermissions();
    }

    public function assignRole(User $user, Organization $organization, Role $role): void
    {
        $this->inOrganization($organization, fn () => $user->assignRole($role->value), $user);
    }

    public function can(User $user, Organization $organization, Permission $permission): bool
    {
        if (! $user->canAccessTenant($organization)) {
            return false;
        }

        $professional = $this->providedAs($user, $organization);
        if ($professional !== null && ! $professional->allows($permission)) {
            return false; // beyond the platform's limit, whatever the role or the owner says
        }

        $change = $this->changes($user, $organization)[$permission->value] ?? null;
        if ($change !== null) {
            return $change->effect === PermissionEffect::Added;
        }

        return $this->roleCan($user, $organization, $permission);
    }

    /**
     * The vetted profile this member was provided under, or null for members the owner added.
     */
    public function providedAs(User $user, Organization $organization): ?VettedProfessional
    {
        return $this->memory->remember("professional|{$user->getKey()}|{$organization->getKey()}", fn () => VettedProfessional::query()
            ->whereIn('id', DB::table('organization_user')->select('vetted_professional_id')
                ->where('organization_id', $organization->getKey())->where('user_id', $user->getKey()))
            ->first());
    }

    /** Whether the user's only role in this organization is Worker (offline mobile app only). */
    public function isWorkerOnlyIn(User $user, Organization $organization): bool
    {
        $names = $this->memory->remember("roles|{$user->getKey()}|{$organization->getKey()}",
            fn () => $this->inOrganization($organization, fn () => $user->getRoleNames()->all(), $user));

        return $names === [Role::Worker->value];
    }

    /** Whether this user may open web pages or panels for this organization. */
    public function canUseWebIn(User $user, Organization $organization): bool
    {
        if ($user->is_platform_admin) {
            return true;
        }

        return $user->canAccessTenant($organization) && ! $this->isWorkerOnlyIn($user, $organization);
    }

    /**
     * Whether this user may sign in to the web app or Filament panels.
     * Users whose only active memberships are as workers use the offline mobile app only.
     */
    public function canAccessWeb(User $user): bool
    {
        if ($user->is_platform_admin) {
            return true;
        }

        return $this->memory->remember("web_access|{$user->getKey()}", function () use ($user): bool {
            $organizations = $user->usableOrganizations()->get();
            if ($organizations->isEmpty()) {
                return true;
            }

            return $organizations->contains(fn (Organization $organization) => ! $this->isWorkerOnlyIn($user, $organization));
        });
    }

    /** Whether the organization panel (/org/...) opens for this member; links to it are shown only then. */
    public function opensPanel(User $user, Organization $organization): bool
    {
        if ($this->isWorkerOnlyIn($user, $organization)) {
            return false;
        }

        return $this->can($user, $organization, Permission::OrganizationPanelOpen);
    }

    /** What the member's role alone gives, before the owner's changes. */
    public function roleCan(User $user, Organization $organization, Permission $permission): bool
    {
        return in_array($permission->value, $this->memory->remember("permissions|{$user->getKey()}|{$organization->getKey()}",
            fn () => $this->inOrganization($organization, fn () => $user->loadMissing(['permissions', 'roles.permissions'])->getAllPermissions()->pluck('name')->all(), $user)), true);
    }

    /** Whether the member has this role in the organization. */
    public function hasRole(User $user, Organization $organization, Role ...$roles): bool
    {
        $names = $this->memory->remember("roles|{$user->getKey()}|{$organization->getKey()}",
            fn () => $this->inOrganization($organization, fn () => $user->getRoleNames()->all(), $user));

        return array_intersect(array_map(fn (Role $role) => $role->value, $roles), $names) !== [];
    }

    /**
     * A permission used on one farm: the member must hold it and either work on that farm or
     * have been given it on every farm of the organization.
     */
    public function canOnFarm(User $user, Farm $farm, Permission $permission): bool
    {
        $organization = $this->organization($farm->organization_id);
        if (! $organization instanceof Organization || ! $this->can($user, $organization, $permission)) {
            return false;
        }

        return $this->onEveryFarm($user, $organization, $permission) || $this->canAccessFarm($user, $farm);
    }

    /** Whether the owner gave this member the permission on every farm of the organization. */
    public function onEveryFarm(User $user, Organization $organization, Permission $permission): bool
    {
        $change = $this->changes($user, $organization)[$permission->value] ?? null;

        return $change !== null && $change->effect === PermissionEffect::Added && $change->scope === PermissionScope::AllFarms;
    }

    /**
     * Whether the farm opens for this member at all: a farm they work on, or any farm when the
     * owner gave them some permission on every farm. What they can do there is asked per permission.
     */
    public function canOpenFarm(User $user, Farm $farm): bool
    {
        if ($this->canAccessFarm($user, $farm)) {
            return true;
        }
        $organization = $this->organization($farm->organization_id);
        if (! $organization instanceof Organization || ! $user->canAccessTenant($organization)) {
            return false;
        }

        return collect($this->changes($user, $organization))->contains(
            fn (MembershipPermission $c) => $c->effect === PermissionEffect::Added && $c->scope === PermissionScope::AllFarms,
        );
    }

    /**
     * The owner's changes to this member's permissions.
     *
     * @return array<string, MembershipPermission>
     */
    public function changes(User $user, Organization $organization): array
    {
        return $this->memory->remember("changes|{$user->getKey()}|{$organization->getKey()}", fn () => MembershipPermission::query()
            ->where('organization_id', $organization->getKey())->where('user_id', $user->getKey())->get()
            ->keyBy(fn (MembershipPermission $c) => $c->permission->value)->all());
    }

    /** Forget everything looked up so far. Saving a change does this by itself (AccessMemory). */
    public function flushChanges(): void
    {
        $this->memory->forget();
    }

    /**
     * Owners and managers see every farm of the organization; everyone else
     * only the farms they are assigned to.
     */
    public function canAccessFarm(User $user, Farm $farm): bool
    {
        $organization = $this->organizationOrFail($farm->organization_id);

        if (! $user->canAccessTenant($organization)) {
            return false;
        }

        return $this->hasRole($user, $organization, Role::OrgOwner, Role::FarmManager)
            || in_array($farm->getKey(), $this->farmIds($user), true);
    }

    /** @return list<string> the farms this person is assigned to, in every organization */
    private function farmIds(User $user): array
    {
        return $this->memory->remember("farms|{$user->getKey()}", fn () => $user->farms()->pluck('farms.id')->all());
    }

    /** The organization with this id, read once. For asking about access: load a fresh one to change it. */
    public function organization(?string $id): ?Organization
    {
        return $id === null ? null : $this->memory->remember("organization|{$id}", fn () => Organization::query()->find($id));
    }

    public function organizationOrFail(string $id): Organization
    {
        return $this->organization($id) ?? throw (new ModelNotFoundException)->setModel(Organization::class, [$id]);
    }

    /** The farm with this id in any organization, read once. For asking about access: load a fresh one to change it. */
    public function farm(?string $id): ?Farm
    {
        return $id === null ? null : $this->memory->remember("farm|{$id}", fn () => Farm::query()->withoutGlobalScopes()->find($id));
    }

    public function farmOrFail(string $id): Farm
    {
        return $this->farm($id) ?? throw (new ModelNotFoundException)->setModel(Farm::class, [$id]);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function inOrganization(Organization $organization, callable $callback, ?User $user = null): mixed
    {
        $previous = $this->registrar->getPermissionsTeamId();
        $this->registrar->setPermissionsTeamId($organization->getKey());
        // Loaded role/permission relations belong to whatever team was active before.
        $user?->unsetRelation('roles')->unsetRelation('permissions');

        try {
            return $callback();
        } finally {
            $this->registrar->setPermissionsTeamId($previous);
            $user?->unsetRelation('roles')->unsetRelation('permissions');
        }
    }
}

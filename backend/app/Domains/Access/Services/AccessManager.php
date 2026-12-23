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
    /** @var array<string, array<string, MembershipPermission>> "user|organization" => permission => change */
    private array $changes = [];

    /** @var array<string, VettedProfessional|false> "user|organization" => the profile the membership came from */
    private array $professionals = [];

    public function __construct(private readonly PermissionRegistrar $registrar) {}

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
     * Loaded once per request.
     */
    public function providedAs(User $user, Organization $organization): ?VettedProfessional
    {
        $key = $user->getKey().'|'.$organization->getKey();
        $this->professionals[$key] ??= VettedProfessional::query()
            ->whereIn('id', DB::table('organization_user')->select('vetted_professional_id')
                ->where('organization_id', $organization->getKey())->where('user_id', $user->getKey()))
            ->first() ?? false;

        return $this->professionals[$key] ?: null;
    }

    /** Whether the organization panel (/org/...) opens for this member; links to it are shown only then. */
    public function opensPanel(User $user, Organization $organization): bool
    {
        return $this->can($user, $organization, Permission::OrganizationPanelOpen);
    }

    /** What the member's role alone gives, before the owner's changes. */
    public function roleCan(User $user, Organization $organization, Permission $permission): bool
    {
        return $this->inOrganization($organization, fn () => $user->hasPermissionTo($permission->value), $user);
    }

    /**
     * A permission used on one farm: the member must hold it and either work on that farm or
     * have been given it on every farm of the organization.
     */
    public function canOnFarm(User $user, Farm $farm, Permission $permission): bool
    {
        $organization = Organization::query()->find($farm->organization_id);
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
        $organization = Organization::query()->find($farm->organization_id);
        if (! $organization instanceof Organization || ! $user->canAccessTenant($organization)) {
            return false;
        }

        return collect($this->changes($user, $organization))->contains(
            fn (MembershipPermission $c) => $c->effect === PermissionEffect::Added && $c->scope === PermissionScope::AllFarms,
        );
    }

    /**
     * The owner's changes to this member's permissions, loaded once per request.
     *
     * @return array<string, MembershipPermission>
     */
    public function changes(User $user, Organization $organization): array
    {
        $key = $user->getKey().'|'.$organization->getKey();

        return $this->changes[$key] ??= MembershipPermission::query()
            ->where('organization_id', $organization->getKey())->where('user_id', $user->getKey())->get()
            ->keyBy(fn (MembershipPermission $c) => $c->permission->value)->all();
    }

    /** Forget loaded changes, after the owner saved new ones. */
    public function flushChanges(): void
    {
        $this->changes = [];
        $this->professionals = [];
    }

    /**
     * Owners and managers see every farm of the organization; everyone else
     * only the farms they are assigned to.
     */
    public function canAccessFarm(User $user, Farm $farm): bool
    {
        /** @var Organization $organization */
        $organization = Organization::query()->findOrFail($farm->organization_id);

        if (! $user->canAccessTenant($organization)) {
            return false;
        }

        $seesAll = $this->inOrganization(
            $organization,
            fn () => $user->hasAnyRole([Role::OrgOwner->value, Role::FarmManager->value]),
            $user,
        );

        return $seesAll || $user->farms()->whereKey($farm->getKey())->exists();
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

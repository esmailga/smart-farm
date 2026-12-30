<?php

namespace App\Domains\Tenancy\Services;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\PermissionEffect;
use App\Domains\Access\Enums\PermissionScope;
use App\Domains\Access\Enums\Role;
use App\Domains\Access\Models\MembershipPermission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Models\Farm;
use App\Domains\Professionals\Models\VettedProfessional;
use App\Domains\Tenancy\Enums\MembershipStatus;
use App\Domains\Tenancy\Enums\MembershipType;
use App\Domains\Tenancy\Models\Membership;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Members of an organization: their role, the farms they work on (owners and farm managers
 * see every farm) and when their access ends. Owners add staff only; outside doctors and
 * engineers are provided by the platform (see Professionals), with their role fixed and
 * their permissions capped by the platform's limit.
 */
class Members
{
    public function __construct(private readonly AccessManager $access) {}

    /** Roles an owner can give; ownership itself is not handed out here. @return list<Role> */
    public static function assignableRoles(): array
    {
        return array_values(array_filter(Role::cases(), fn (Role $r) => $r !== Role::OrgOwner));
    }

    public static function seesEveryFarm(?Role $role): bool
    {
        return in_array($role, [Role::OrgOwner, Role::FarmManager], true);
    }

    /**
     * Adds someone by email. A new account gets a temporary password, returned so the
     * owner can pass it on (it is not stored anywhere readable).
     *
     * @param  array{email: string, name?: string|null, role: string, membership_type?: string, farm_ids?: list<string>, expires_at?: string|null}  $data
     * @return array{membership: Membership, password: string|null}
     */
    public function add(Organization $organization, array $data, User $by): array
    {
        if (MembershipType::tryFrom($data['membership_type'] ?? MembershipType::Member->value) !== MembershipType::Member) {
            throw ValidationException::withMessages(['membership_type' => __('messages.consultants_from_platform')]);
        }
        $email = mb_strtolower(trim($data['email']));
        $user = User::query()->whereRaw('lower(email) = ?', [$email])->first();
        if ($user && $user->organizations()->whereKey($organization->id)->exists()) {
            throw ValidationException::withMessages(['email' => __('messages.member_exists')]);
        }
        if (! $user && blank($data['name'] ?? null)) {
            throw ValidationException::withMessages(['name' => __('validation.required', ['attribute' => __('fields.name')])]);
        }

        $password = null;

        return DB::transaction(function () use ($organization, $data, $by, $email, $user, &$password): array {
            if (! $user) {
                $password = Str::password(12, symbols: false);
                $user = User::query()->create([
                    'name' => trim((string) $data['name']), 'email' => $email, 'password' => $password,
                    'locale' => $organization->default_locale ?: config('app.locale'),
                ]);
            }
            $user->organizations()->attach($organization->id, [
                'id' => (string) Str::uuid7(),
                'membership_type' => MembershipType::Member->value,
                'status' => MembershipStatus::Active->value,
                'invited_by_id' => $by->id,
                'expires_at' => $data['expires_at'] ?? null,
            ]);
            if ($user->current_organization_id === null) {
                $user->forceFill(['current_organization_id' => $organization->id])->save();
            }
            $membership = Membership::query()->where('organization_id', $organization->id)->where('user_id', $user->id)->firstOrFail();
            $this->update($membership, ['role' => $data['role'], 'farm_ids' => $data['farm_ids'] ?? []]);

            return ['membership' => $membership, 'password' => $password];
        });
    }

    /** @param array{role?: string|null, farm_ids?: list<string>} $data */
    public function update(Membership $membership, array $data): void
    {
        $organization = Organization::query()->findOrFail($membership->organization_id);
        $user = User::query()->findOrFail($membership->user_id);
        $current = $this->role($membership);
        if ($current === Role::OrgOwner) {
            return; // owners keep their role and see every farm
        }

        $role = isset($data['role']) ? Role::from($data['role']) : $current;
        if ($role === Role::OrgOwner) {
            throw ValidationException::withMessages(['role' => __('messages.member_role_not_allowed')]);
        }
        $professional = $this->providedAs($membership);
        if ($professional !== null && $role !== $professional->type->role()) {
            throw ValidationException::withMessages(['role' => __('messages.provided_role_fixed')]);
        }
        if ($role !== null && $role !== $current) {
            $this->access->inOrganization($organization, fn () => $user->syncRoles([$role->value]), $user);
            // Changes were made against the old role, so a new role starts from its own defaults.
            $this->resetPermissions($membership);
        }

        $farmIds = Farm::query()->withoutGlobalScopes()->where('organization_id', $organization->id)
            ->whereIn('id', $data['farm_ids'] ?? [])->pluck('id')->all();
        $all = Farm::query()->withoutGlobalScopes()->where('organization_id', $organization->id)->pluck('id');
        $keep = self::seesEveryFarm($role) ? [] : $farmIds;
        $existing = DB::table('farm_user')->where('user_id', $user->id)->whereIn('farm_id', $all)->pluck('farm_id')->all();
        $this->assertRoomOnFarms(array_values(array_diff($keep, $existing)));
        DB::table('farm_user')->where('user_id', $user->id)->whereIn('farm_id', array_diff($existing, $keep))->delete();
        foreach (array_diff($keep, $existing) as $farmId) {
            DB::table('farm_user')->insert(['id' => (string) Str::uuid7(), 'farm_id' => $farmId, 'user_id' => $user->id, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /**
     * The farm's package can cap how many people are assigned to it (owners and farm
     * managers, who see every farm, are not counted).
     *
     * @param  list<string>  $farmIds  farms the person is being added to
     */
    private function assertRoomOnFarms(array $farmIds): void
    {
        $entitlements = app(Entitlements::class);
        foreach (Farm::query()->withoutGlobalScopes()->whereIn('id', $farmIds)->get() as $farm) {
            $limit = $entitlements->definedLimit($farm, FeatureCode::MaxUsers);
            if ($limit === null) {
                continue;
            }
            if (DB::table('farm_user')->where('farm_id', $farm->id)->count() + 1 > $limit) {
                throw ValidationException::withMessages(['farm_ids' => __('messages.member_limit_reached', ['farm' => $farm->name, 'limit' => $limit])]);
            }
        }
    }

    /** The platform profile this member was provided under; null for staff the owner added. */
    public function providedAs(Membership $membership): ?VettedProfessional
    {
        return $membership->vetted_professional_id ? VettedProfessional::query()->find($membership->vetted_professional_id) : null;
    }

    /** Whether the platform lets this member hold the permission (always, for staff). */
    public function platformAllows(Membership $membership, Permission $permission): bool
    {
        $professional = $this->providedAs($membership);

        return $professional === null || $professional->allows($permission);
    }

    /**
     * The owner's changes to this member's permissions.
     *
     * @return array<string, MembershipPermission> permission => change
     */
    public function permissionChanges(Membership $membership): array
    {
        return MembershipPermission::query()->where('membership_id', $membership->id)->get()
            ->keyBy(fn (MembershipPermission $c) => $c->permission->value)->all();
    }

    /** Whether the member's role alone gives this permission. */
    public function roleHas(Membership $membership, Permission $permission): bool
    {
        $organization = Organization::query()->findOrFail($membership->organization_id);
        $user = User::query()->findOrFail($membership->user_id);

        return $this->access->roleCan($user, $organization, $permission);
    }

    /**
     * Saves the permissions the owner ticked for one member. Only differences from the role are
     * stored: a ticked permission the role lacks is "added", an unticked one it has is "removed".
     * A ticked farm permission set to "All farms" is stored as added too, since it reaches
     * further than the role does.
     *
     * @param  array<string, array{allowed: bool, scope?: PermissionScope|string|null}>  $permissions  permission => choice
     */
    public function savePermissions(Membership $membership, array $permissions, User $by): void
    {
        $role = $this->role($membership);
        if ($role === Role::OrgOwner) {
            throw ValidationException::withMessages(['permissions' => __('messages.owner_permissions_fixed')]);
        }
        $organization = Organization::query()->findOrFail($membership->organization_id);
        $user = User::query()->findOrFail($membership->user_id);
        $seesEveryFarm = self::seesEveryFarm($role);
        $professional = $this->providedAs($membership);

        DB::transaction(function () use ($membership, $permissions, $by, $organization, $user, $role, $seesEveryFarm, $professional): void {
            $existing = $this->permissionChanges($membership);
            foreach ($permissions as $value => $choice) {
                $permission = Permission::tryFrom($value);
                if ($permission === null || $permission->isOwnerOnly() || ($role === Role::Worker && $permission === Permission::OrganizationPanelOpen)) {
                    continue;
                }
                $allowed = (bool) $choice['allowed'];
                if ($allowed && $professional !== null && ! $professional->allows($permission)) {
                    throw ValidationException::withMessages(['permissions' => __('messages.permission_beyond_platform_limit', ['permission' => $permission->getLabel()])]);
                }
                $chosen = $choice['scope'] ?? null;
                $scope = $permission->isFarmScoped() && ! $seesEveryFarm
                    ? (($chosen instanceof PermissionScope ? $chosen : PermissionScope::tryFrom((string) $chosen)) ?? PermissionScope::AssignedFarms) : null;
                $fromRole = $this->access->roleCan($user, $organization, $permission);

                $effect = match (true) {
                    $allowed && (! $fromRole || $scope === PermissionScope::AllFarms) => PermissionEffect::Added,
                    ! $allowed && $fromRole => PermissionEffect::Removed,
                    default => null,
                };
                $change = $existing[$value] ?? null;
                if ($effect === null) {
                    $change?->delete();

                    continue;
                }
                $attributes = ['effect' => $effect, 'scope' => $effect === PermissionEffect::Added ? $scope : null];
                if ($change !== null && $change->effect === $attributes['effect'] && $change->scope === $attributes['scope']) {
                    continue;
                }
                ($change ?? new MembershipPermission([
                    'membership_id' => $membership->id, 'organization_id' => $organization->id,
                    'user_id' => $user->id, 'permission' => $permission,
                ]))->fill([...$attributes, 'set_by' => $by->id])->save();
            }
        });
        $this->access->flushChanges();
    }

    /** Clears every change, so the member has exactly their role's permissions again. */
    public function resetPermissions(Membership $membership): void
    {
        MembershipPermission::query()->where('membership_id', $membership->id)->get()->each->delete();
        $this->access->flushChanges();
    }

    public function role(Membership $membership): ?Role
    {
        $organization = Organization::query()->findOrFail($membership->organization_id);
        $user = User::query()->findOrFail($membership->user_id);
        $name = $this->access->inOrganization($organization, fn () => $user->getRoleNames()->first(), $user);

        return $name ? Role::tryFrom($name) : null;
    }

    /** @return list<string> */
    public function farmIds(Membership $membership): array
    {
        return DB::table('farm_user')->join('farms', 'farms.id', '=', 'farm_user.farm_id')
            ->where('farms.organization_id', $membership->organization_id)->where('farm_user.user_id', $membership->user_id)
            ->pluck('farm_user.farm_id')->all();
    }
}

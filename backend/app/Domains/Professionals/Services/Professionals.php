<?php

namespace App\Domains\Professionals\Services;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\Role;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Models\Farm;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Professionals\Enums\EngineerNeed;
use App\Domains\Professionals\Enums\ProfessionalStatus;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Domains\Professionals\Enums\RequestStatus;
use App\Domains\Professionals\Enums\RequestUrgency;
use App\Domains\Professionals\Models\ProfessionalRequest;
use App\Domains\Professionals\Models\VettedProfessional;
use App\Domains\Professionals\Notifications\ProfessionalsNotification;
use App\Domains\Tenancy\Enums\MembershipStatus;
use App\Domains\Tenancy\Enums\MembershipType;
use App\Domains\Tenancy\Models\Membership;
use App\Domains\Tenancy\Models\Organization;
use App\Domains\Tenancy\Services\Members;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Doctors and engineers the platform vets and provides. The platform admin keeps the list and
 * each person's permission limit; organizations ask for a doctor or an engineer on farms with
 * the matching add-on, and the admin assigns someone, who then joins the organization on
 * those farms. Owners can't add outside doctors or engineers themselves.
 */
class Professionals
{
    public function __construct(
        private readonly AccessManager $access,
        private readonly Members $members,
        private readonly Entitlements $entitlements,
    ) {}

    /**
     * @param  array{permissions?: list<string>|null, region?: string|null, languages?: list<string>|null, specialties?: string|null, notes?: string|null}  $data
     */
    public function vet(User $user, ProfessionalType $type, array $data, User $by): VettedProfessional
    {
        if (VettedProfessional::query()->where('user_id', $user->id)->exists()) {
            throw ValidationException::withMessages(['user_id' => __('messages.professional_exists')]);
        }

        return VettedProfessional::query()->create([
            'user_id' => $user->id,
            'type' => $type,
            'status' => ProfessionalStatus::Active,
            'permissions' => self::cleanPermissions($data['permissions'] ?? VettedProfessional::defaultPermissions($type)),
            'region' => $data['region'] ?? null,
            'languages' => $data['languages'] ?? null,
            'specialties' => $data['specialties'] ?? null,
            'notes' => $data['notes'] ?? null,
            'vetted_by' => $by->id,
            'vetted_at' => now(),
        ]);
    }

    /** @param list<string> $permissions */
    public function setLimit(VettedProfessional $professional, array $permissions): void
    {
        $professional->update(['permissions' => self::cleanPermissions($permissions)]);
        $this->access->flushChanges();
    }

    /**
     * Known permissions only, never the owner's own.
     *
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public static function cleanPermissions(array $permissions): array
    {
        return array_values(array_unique(array_filter($permissions, function (string $value): bool {
            $permission = Permission::tryFrom($value);

            return $permission !== null && ! $permission->isOwnerOnly();
        })));
    }

    /** They lose access in every organization they were provided to, and the owners are told. */
    public function withdraw(VettedProfessional $professional, string $reason, User $by): void
    {
        $professional->update(['status' => ProfessionalStatus::Withdrawn, 'withdrawn_at' => now(), 'withdrawal_reason' => $reason]);
        $this->access->flushChanges();
        foreach ($this->organizationsServed($professional) as $organization) {
            Notification::send($this->owners($organization), new ProfessionalsNotification('withdrawn', professionalId: $professional->id, organizationId: $organization->id));
        }
    }

    public function reinstate(VettedProfessional $professional): void
    {
        $professional->update(['status' => ProfessionalStatus::Active, 'withdrawn_at' => null, 'withdrawal_reason' => null]);
        $this->access->flushChanges();
    }

    /** @return Collection<int, Organization> */
    public function organizationsServed(VettedProfessional $professional): Collection
    {
        return Organization::query()->whereIn('id', Membership::query()
            ->where('vetted_professional_id', $professional->id)->select('organization_id'))->orderBy('name')->get();
    }

    /** Requests they are working on now, to judge how busy they are. */
    public function workload(VettedProfessional $professional): int
    {
        return ProfessionalRequest::query()->withoutGlobalScopes()->where('vetted_professional_id', $professional->id)
            ->whereIn('status', array_map(fn (RequestStatus $s) => $s->value, array_filter(RequestStatus::cases(), fn (RequestStatus $s) => $s->hasProfessional())))
            ->count();
    }

    /**
     * Farms of the organization that can have this kind of professional (the matching add-on).
     *
     * @return Collection<int, Farm>
     */
    public function requestableFarms(Organization $organization, ProfessionalType $type): Collection
    {
        return Farm::query()->withoutGlobalScopes()->where('organization_id', $organization->id)->whereNull('deleted_at')
            ->orderBy('name')->get()
            ->filter(fn (Farm $farm) => $this->entitlements->enabled($farm, $type->addOn()))->values();
    }

    public function canRequest(User $user, Organization $organization, ProfessionalType $type): bool
    {
        return $this->access->can($user, $organization, $type->requestPermission())
            && $this->requestableFarms($organization, $type)->isNotEmpty();
    }

    /**
     * An organization asks the platform for a doctor or an engineer.
     *
     * @param  array{farm_ids: list<string>, details: string, crops?: string|null, needs?: list<string>|null, health_case_ids?: list<string>|null, urgency?: string|null, language?: string|null}  $data
     */
    public function submit(Organization $organization, ProfessionalType $type, array $data, User $by): ProfessionalRequest
    {
        if (! $by->is_platform_admin && ! $this->access->can($by, $organization, $type->requestPermission())) {
            throw new AuthorizationException;
        }
        $allowed = $this->requestableFarms($organization, $type)->pluck('id')->all();
        $farmIds = array_values(array_intersect($allowed, $data['farm_ids'] ?? []));
        if ($farmIds === []) {
            throw ValidationException::withMessages(['farm_ids' => __('messages.request_needs_add_on_farm')]);
        }
        $caseIds = $type === ProfessionalType::Doctor
            ? HealthCase::query()->withoutGlobalScopes()->where('organization_id', $organization->id)
                ->whereIn('farm_id', $farmIds)->whereIn('id', $data['health_case_ids'] ?? [])->pluck('id')->all()
            : [];
        $needs = $type === ProfessionalType::Engineer
            ? array_values(array_filter($data['needs'] ?? [], fn ($n) => EngineerNeed::tryFrom((string) $n) !== null))
            : [];

        $request = ProfessionalRequest::query()->create([
            'organization_id' => $organization->id,
            'type' => $type,
            'status' => RequestStatus::Open,
            'farm_ids' => $farmIds,
            'crops' => $data['crops'] ?? null,
            'details' => trim($data['details']),
            'needs' => $needs ?: null,
            'health_case_ids' => $caseIds ?: null,
            'urgency' => RequestUrgency::tryFrom((string) ($data['urgency'] ?? '')) ?? RequestUrgency::Normal,
            'language' => $data['language'] ?? null,
            'requested_by' => $by->id,
        ]);
        $this->notifyPlatform('submitted', $request);

        return $request;
    }

    /**
     * The platform admin gives the request to a vetted professional of the matching kind. When
     * the organization asked for a replacement, the previous person leaves those farms.
     */
    public function assign(ProfessionalRequest $request, VettedProfessional $professional, User $by): void
    {
        if (! in_array($request->status, [RequestStatus::Open, RequestStatus::ReplacementRequested], true)) {
            throw ValidationException::withMessages(['status' => __('messages.request_not_open')]);
        }
        if (! $professional->isActive() || $professional->type !== $request->type) {
            throw ValidationException::withMessages(['vetted_professional_id' => __('messages.professional_wrong_type')]);
        }
        $organization = Organization::query()->findOrFail($request->organization_id);
        $previous = $request->vetted_professional_id !== null && $request->vetted_professional_id !== $professional->id
            ? VettedProfessional::query()->find($request->vetted_professional_id) : null;

        DB::transaction(function () use ($request, $professional, $by, $organization, $previous): void {
            $this->provide($professional, $organization, $request->farm_ids, $by);
            $request->update([
                'vetted_professional_id' => $professional->id, 'status' => RequestStatus::Assigned,
                'assigned_at' => now(), 'handled_by' => $by->id, 'platform_note' => null,
            ]);
            if ($previous !== null) {
                $this->leave($previous, $organization);
            }
        });

        $people = $this->orgPeople($request)->push($professional->user)->unique('id');
        Notification::send($people, new ProfessionalsNotification('assigned', requestId: $request->id));
        if ($previous !== null) {
            $previous->user->notify(new ProfessionalsNotification('released', requestId: $request->id, professionalId: $previous->id));
        }
    }

    /**
     * Turns down a new request, or keeps things as they are after a replacement or release
     * was asked for.
     */
    public function decline(ProfessionalRequest $request, string $reason, User $by): void
    {
        $status = match ($request->status) {
            RequestStatus::Open => RequestStatus::Declined,
            RequestStatus::ReplacementRequested, RequestStatus::ReleaseRequested => RequestStatus::Assigned,
            default => throw ValidationException::withMessages(['status' => __('messages.request_not_open')]),
        };
        $request->update(['status' => $status, 'platform_note' => $reason, 'handled_by' => $by->id]);
        Notification::send($this->orgPeople($request), new ProfessionalsNotification('declined', requestId: $request->id));
    }

    public function askReplacement(ProfessionalRequest $request, string $note, User $by): void
    {
        $this->ownerStep($request, $by, RequestStatus::Assigned, RequestStatus::ReplacementRequested, $note);
        $this->notifyPlatform('replacement_requested', $request);
    }

    public function askRelease(ProfessionalRequest $request, string $note, User $by): void
    {
        $this->ownerStep($request, $by, RequestStatus::Assigned, RequestStatus::ReleaseRequested, $note);
        $this->notifyPlatform('release_requested', $request);
    }

    public function cancel(ProfessionalRequest $request, User $by): void
    {
        $this->ownerStep($request, $by, RequestStatus::Open, RequestStatus::Cancelled, null);
    }

    /** Whether this person may follow up on the organization's requests of this kind. */
    public function canFollowUp(User $user, ProfessionalRequest $request): bool
    {
        $organization = Organization::query()->find($request->organization_id);

        return $organization instanceof Organization
            && ($this->access->can($user, $organization, $request->type->requestPermission())
                || $this->access->can($user, $organization, Permission::MembersManage));
    }

    private function ownerStep(ProfessionalRequest $request, User $by, RequestStatus $from, RequestStatus $to, ?string $note): void
    {
        if (! $this->canFollowUp($by, $request)) {
            throw new AuthorizationException;
        }
        if ($request->status !== $from) {
            throw ValidationException::withMessages(['status' => __('messages.request_not_open')]);
        }
        $request->update(['status' => $to, 'owner_note' => $note]);
    }

    /** The platform admin ends the professional's work under this request. */
    public function release(ProfessionalRequest $request, User $by): void
    {
        if (! $request->status->hasProfessional() || $request->vetted_professional_id === null) {
            throw ValidationException::withMessages(['status' => __('messages.request_not_open')]);
        }
        $professional = VettedProfessional::query()->findOrFail($request->vetted_professional_id);
        $organization = Organization::query()->findOrFail($request->organization_id);
        DB::transaction(function () use ($request, $by, $professional, $organization): void {
            $request->update(['status' => RequestStatus::Released, 'handled_by' => $by->id]);
            $this->leave($professional, $organization);
        });
        $people = $this->orgPeople($request)->push($professional->user)->unique('id');
        Notification::send($people, new ProfessionalsNotification('released', requestId: $request->id, professionalId: $professional->id));
    }

    /**
     * The platform admin provides someone to an organization directly, without a request from
     * it (for example a consultant the owner had added before, once vetted). Recorded as an
     * assigned request, so the organization follows up on it like any other.
     *
     * @param  list<string>  $farmIds
     */
    public function provideDirectly(VettedProfessional $professional, Organization $organization, array $farmIds, User $by): ProfessionalRequest
    {
        if (! $professional->isActive()) {
            throw ValidationException::withMessages(['vetted_professional_id' => __('messages.professional_wrong_type')]);
        }
        $allowed = $this->requestableFarms($organization, $professional->type)->pluck('id')->all();
        $farmIds = array_values(array_intersect($allowed, $farmIds));
        if ($farmIds === []) {
            throw ValidationException::withMessages(['farm_ids' => __('messages.request_needs_add_on_farm')]);
        }

        $request = DB::transaction(function () use ($professional, $organization, $farmIds, $by): ProfessionalRequest {
            $this->provide($professional, $organization, $farmIds, $by);

            return ProfessionalRequest::query()->create([
                'organization_id' => $organization->id, 'type' => $professional->type, 'status' => RequestStatus::Assigned,
                'farm_ids' => $farmIds, 'details' => __('messages.provided_by_platform'), 'urgency' => RequestUrgency::Normal,
                'requested_by' => $by->id, 'vetted_professional_id' => $professional->id, 'handled_by' => $by->id, 'assigned_at' => now(),
            ]);
        });
        $people = $this->owners($organization)->push($professional->user)->unique('id');
        Notification::send($people, new ProfessionalsNotification('assigned', requestId: $request->id));

        return $request;
    }

    /**
     * Joins the professional to the organization on these farms (added to any farms they
     * already work on there), with their vetted role. Someone already in the organization,
     * such as a consultant the owner added before, becomes provided by the platform.
     *
     * @param  list<string>  $farmIds
     */
    private function provide(VettedProfessional $professional, Organization $organization, array $farmIds, User $by): void
    {
        $user = $professional->user;
        $membership = Membership::query()->where('organization_id', $organization->id)->where('user_id', $user->id)->first();
        if ($membership !== null && $this->members->role($membership) === Role::OrgOwner) {
            throw ValidationException::withMessages(['vetted_professional_id' => __('messages.professional_is_owner')]);
        }
        if ($membership === null) {
            $user->organizations()->attach($organization->id, [
                'id' => (string) Str::uuid7(),
                'membership_type' => MembershipType::Consultant->value,
                'vetted_professional_id' => $professional->id,
                'status' => MembershipStatus::Active->value,
                'invited_by_id' => $by->id,
            ]);
            if ($user->current_organization_id === null) {
                $user->forceFill(['current_organization_id' => $organization->id])->save();
            }
            $membership = Membership::query()->where('organization_id', $organization->id)->where('user_id', $user->id)->firstOrFail();
            $current = [];
        } else {
            $membership->forceFill([
                'membership_type' => MembershipType::Consultant, 'vetted_professional_id' => $professional->id,
                'status' => MembershipStatus::Active, 'expires_at' => null,
            ])->save();
            $current = $this->members->farmIds($membership);
        }
        $this->access->flushChanges();
        $this->members->update($membership, [
            'role' => $professional->type->role()->value,
            'farm_ids' => array_values(array_unique([...$current, ...$farmIds])),
        ]);
        $this->access->flushChanges();
    }

    /**
     * Takes the professional off the farms that no other request of theirs in this organization
     * still needs; with none left, they leave the organization.
     */
    private function leave(VettedProfessional $professional, Organization $organization): void
    {
        $membership = Membership::query()->where('organization_id', $organization->id)->where('user_id', $professional->user_id)->first();
        if ($membership === null) {
            return;
        }
        $stillNeeded = ProfessionalRequest::query()->withoutGlobalScopes()
            ->where('organization_id', $organization->id)->where('vetted_professional_id', $professional->id)
            ->whereIn('status', [RequestStatus::Assigned->value, RequestStatus::ReplacementRequested->value, RequestStatus::ReleaseRequested->value])
            ->get()->flatMap(fn (ProfessionalRequest $r) => $r->farm_ids)->unique()->values()->all();

        if ($stillNeeded !== []) {
            $this->members->update($membership, ['farm_ids' => $stillNeeded]);
        } else {
            $farmIds = Farm::query()->withoutGlobalScopes()->where('organization_id', $organization->id)->pluck('id');
            DB::table('farm_user')->where('user_id', $professional->user_id)->whereIn('farm_id', $farmIds)->delete();
            $this->access->inOrganization($organization, fn () => $professional->user->syncRoles([]), $professional->user);
            $membership->delete();
            if ($professional->user->current_organization_id === $organization->id) {
                $professional->user->forceFill(['current_organization_id' => null])->save();
            }
        }
        $this->access->flushChanges();
    }

    /** @return \Illuminate\Support\Collection<int, User> */
    public function owners(Organization $organization): \Illuminate\Support\Collection
    {
        return User::query()->where('is_active', true)->whereIn('id', DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('roles.name', Role::OrgOwner->value)
            ->where('model_has_roles.organization_id', $organization->id)
            ->select('model_has_roles.model_id'))->get()->toBase();
    }

    /**
     * The person who asked and the organization's owners.
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    private function orgPeople(ProfessionalRequest $request): \Illuminate\Support\Collection
    {
        $organization = Organization::query()->findOrFail($request->organization_id);
        $people = $this->owners($organization);
        $requester = $request->requested_by ? User::query()->find($request->requested_by) : null;
        if ($requester !== null && ! $requester->is_platform_admin) {
            $people->push($requester);
        }

        return $people->unique('id')->values();
    }

    private function notifyPlatform(string $event, ProfessionalRequest $request): void
    {
        Notification::send(User::query()->where('is_platform_admin', true)->where('is_active', true)->get(),
            new ProfessionalsNotification($event, requestId: $request->id));
    }
}

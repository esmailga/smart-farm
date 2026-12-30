<?php

namespace App\Domains\Professionals\Services;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\Role;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Professionals\Enums\EngineerNeed;
use App\Domains\Professionals\Enums\ProfessionalStatus;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Domains\Professionals\Enums\RequestUrgency;
use App\Domains\Professionals\Enums\VisitRequestStatus;
use App\Domains\Professionals\Enums\VisitTimeSlot;
use App\Domains\Professionals\Models\OnSiteVisitRequest;
use App\Domains\Professionals\Models\VettedProfessional;
use App\Domains\Professionals\Notifications\OnSiteVisitNotification;
use App\Domains\Tenancy\Enums\MembershipStatus;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Physical on-site visit requests from organizations for platform-provided plant protection
 * engineers (agricultural doctors) and agricultural engineers: submission, scheduling by
 * platform admins, completion with a visit summary, declining, and cancellation.
 */
class OnSiteVisits
{
    public function __construct(
        private readonly AccessManager $access,
        private readonly Entitlements $entitlements,
    ) {}

    /**
     * Farms the user has permission to request this kind of on-site visit for (regardless of add-on).
     *
     * @return Collection<int, Farm>
     */
    public function permittedFarms(User $user, Organization $organization, ProfessionalType $type): Collection
    {
        return Farm::query()->withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get()
            ->filter(fn (Farm $farm) => $this->access->canOnFarm($user, $farm, $type->visitRequestPermission()))
            ->values();
    }

    /**
     * Farms the user may request an on-site visit for right now (both permission and matching add-on).
     *
     * @return Collection<int, Farm>
     */
    public function requestableFarms(User $user, Organization $organization, ProfessionalType $type): Collection
    {
        return $this->permittedFarms($user, $organization, $type)
            ->filter(fn (Farm $farm) => $this->entitlements->enabled($farm, $type->addOn()))
            ->values();
    }

    public function canRequestOnFarm(User $user, Farm $farm, ProfessionalType $type): bool
    {
        return $this->access->canOnFarm($user, $farm, $type->visitRequestPermission());
    }

    public function farmHasAddOn(Farm $farm, ProfessionalType $type): bool
    {
        return $this->entitlements->enabled($farm, $type->addOn());
    }

    /**
     * Platform-provided vetted professionals already assigned to this farm of the matching type.
     *
     * @return Collection<int, VettedProfessional>
     */
    public function assignedProfessionalsForFarm(Farm $farm, ProfessionalType $type): Collection
    {
        $professionalIds = DB::table('organization_user as m')
            ->join('farm_user as fu', 'fu.user_id', '=', 'm.user_id')
            ->where('m.organization_id', $farm->organization_id)
            ->where('m.status', MembershipStatus::Active->value)
            ->whereNotNull('m.vetted_professional_id')
            ->where('fu.farm_id', $farm->id)
            ->pluck('m.vetted_professional_id')
            ->unique()
            ->all();

        if ($professionalIds === []) {
            return collect();
        }

        return VettedProfessional::query()
            ->with('user')
            ->whereIn('id', $professionalIds)
            ->where('type', $type->value)
            ->where('status', ProfessionalStatus::Active->value)
            ->get()
            ->sortBy('user.name')
            ->values();
    }

    /**
     * Organization submits an on-site visit request for a specific farm.
     *
     * @param  array{preferred_date: string, preferred_time?: string|null, urgency?: string|null, details: string,
     *     land_unit_id?: string|null, health_case_id?: string|null, needs?: list<string>|null,
     *     preferred_professional_id?: string|null, contact_name?: string|null, contact_phone?: string|null,
     *     language?: string|null}  $data
     */
    public function submit(Organization $organization, Farm $farm, ProfessionalType $type, array $data, User $by): OnSiteVisitRequest
    {
        if ($farm->organization_id !== $organization->id || $farm->deleted_at !== null) {
            throw ValidationException::withMessages(['farm_id' => __('messages.visit_farm_invalid')]);
        }

        if (! $by->is_platform_admin && ! $this->access->canOnFarm($by, $farm, $type->visitRequestPermission())) {
            throw new AuthorizationException;
        }

        if (! $this->entitlements->enabled($farm, $type->addOn())) {
            throw ValidationException::withMessages(['farm_id' => __('messages.visit_needs_add_on')]);
        }

        $landUnitId = null;
        if (! empty($data['land_unit_id'])) {
            $unit = LandUnit::query()->withoutGlobalScopes()
                ->where('farm_id', $farm->id)
                ->whereNull('deleted_at')
                ->find($data['land_unit_id']);
            if ($unit === null) {
                throw ValidationException::withMessages(['land_unit_id' => __('messages.visit_land_unit_invalid')]);
            }
            $landUnitId = $unit->id;
        }

        $healthCaseId = null;
        if ($type === ProfessionalType::Doctor && ! empty($data['health_case_id'])) {
            $case = HealthCase::query()->withoutGlobalScopes()
                ->where('organization_id', $organization->id)
                ->where('farm_id', $farm->id)
                ->find($data['health_case_id']);
            if ($case === null) {
                throw ValidationException::withMessages(['health_case_id' => __('messages.visit_case_invalid')]);
            }
            $healthCaseId = $case->id;
            $landUnitId ??= $case->land_unit_id;
        }

        $preferredProfessionalId = null;
        if (! empty($data['preferred_professional_id'])) {
            $preferred = VettedProfessional::query()
                ->where('id', $data['preferred_professional_id'])
                ->where('type', $type->value)
                ->where('status', ProfessionalStatus::Active->value)
                ->first();
            if ($preferred === null) {
                throw ValidationException::withMessages(['preferred_professional_id' => __('messages.professional_wrong_type')]);
            }
            $preferredProfessionalId = $preferred->id;
        }

        $needs = $type === ProfessionalType::Engineer
            ? array_values(array_filter($data['needs'] ?? [], fn ($n) => EngineerNeed::tryFrom((string) $n) !== null))
            : [];

        $visit = OnSiteVisitRequest::query()->create([
            'organization_id' => $organization->id,
            'farm_id' => $farm->id,
            'land_unit_id' => $landUnitId,
            'health_case_id' => $healthCaseId,
            'type' => $type,
            'status' => VisitRequestStatus::Open,
            'urgency' => RequestUrgency::tryFrom((string) ($data['urgency'] ?? '')) ?? RequestUrgency::Normal,
            'preferred_date' => Carbon::parse($data['preferred_date'])->toDateString(),
            'preferred_time' => VisitTimeSlot::tryFrom((string) ($data['preferred_time'] ?? '')) ?? VisitTimeSlot::Anytime,
            'details' => trim($data['details']),
            'needs' => $needs ?: null,
            'contact_name' => filled($data['contact_name'] ?? null) ? trim((string) $data['contact_name']) : $by->name,
            'contact_phone' => filled($data['contact_phone'] ?? null) ? trim((string) $data['contact_phone']) : $by->phone,
            'language' => $data['language'] ?? $by->locale,
            'requested_by' => $by->id,
            'preferred_professional_id' => $preferredProfessionalId,
        ]);

        $this->notifyPlatform('submitted', $visit);

        return $visit;
    }

    /**
     * Platform admin schedules (or reschedules) the visit and assigns a vetted professional.
     */
    public function schedule(OnSiteVisitRequest $visit, VettedProfessional $professional, Carbon|string $scheduledFor, ?string $platformNote, User $by): void
    {
        if (! $by->is_platform_admin) {
            throw new AuthorizationException;
        }
        if (! $visit->status->isActive()) {
            throw ValidationException::withMessages(['status' => __('messages.visit_not_active')]);
        }
        if (! $professional->isActive() || $professional->type !== $visit->type) {
            throw ValidationException::withMessages(['vetted_professional_id' => __('messages.professional_wrong_type')]);
        }

        $wasScheduled = $visit->status === VisitRequestStatus::Scheduled;
        $previous = $visit->vetted_professional_id !== null && $visit->vetted_professional_id !== $professional->id
            ? VettedProfessional::query()->with('user')->find($visit->vetted_professional_id)
            : null;

        $visit->update([
            'vetted_professional_id' => $professional->id,
            'status' => VisitRequestStatus::Scheduled,
            'scheduled_for' => $scheduledFor instanceof Carbon ? $scheduledFor : Carbon::parse($scheduledFor),
            'handled_by' => $by->id,
            'platform_note' => filled($platformNote) ? trim($platformNote) : $visit->platform_note,
        ]);

        $event = $wasScheduled ? 'rescheduled' : 'scheduled';
        $recipients = $this->orgPeople($visit)->push($professional->user)->unique('id');
        Notification::send($recipients, new OnSiteVisitNotification($event, visitId: $visit->id));

        if ($previous?->user !== null) {
            $previous->user->notify(new OnSiteVisitNotification('reassigned_away', visitId: $visit->id, professionalId: $previous->id));
        }
    }

    /**
     * Marks a scheduled visit completed (by the assigned vetted professional or a platform admin).
     */
    public function complete(OnSiteVisitRequest $visit, ?string $visitSummary, User $by): void
    {
        $isAssigned = $visit->professional?->user_id === $by->id;
        if (! $by->is_platform_admin && ! $isAssigned) {
            throw new AuthorizationException;
        }
        if ($visit->status !== VisitRequestStatus::Scheduled) {
            throw ValidationException::withMessages(['status' => __('messages.visit_not_scheduled')]);
        }

        $visit->update([
            'status' => VisitRequestStatus::Completed,
            'completed_at' => now(),
            'completed_by' => $by->id,
            'visit_summary' => filled($visitSummary) ? trim($visitSummary) : null,
        ]);

        Notification::send($this->orgPeople($visit), new OnSiteVisitNotification('completed', visitId: $visit->id));
    }

    /**
     * Platform admin declines an active visit request with a reason.
     */
    public function decline(OnSiteVisitRequest $visit, string $reason, User $by): void
    {
        if (! $by->is_platform_admin) {
            throw new AuthorizationException;
        }
        if (! $visit->status->isActive()) {
            throw ValidationException::withMessages(['status' => __('messages.visit_not_active')]);
        }

        $visit->update([
            'status' => VisitRequestStatus::Declined,
            'handled_by' => $by->id,
            'platform_note' => trim($reason),
        ]);

        $recipients = $this->orgPeople($visit);
        if ($visit->professional?->user !== null) {
            $recipients = $recipients->push($visit->professional->user)->unique('id');
        }
        Notification::send($recipients, new OnSiteVisitNotification('declined', visitId: $visit->id));
    }

    /**
     * Organization member cancels an open or scheduled visit request.
     */
    public function cancel(OnSiteVisitRequest $visit, ?string $note, User $by): void
    {
        if (! $by->is_platform_admin && $visit->requested_by !== $by->id && ! $this->canFollowUp($by, $visit)) {
            throw new AuthorizationException;
        }
        if (! $visit->status->isActive()) {
            throw ValidationException::withMessages(['status' => __('messages.visit_not_active')]);
        }

        $assignedUser = $visit->professional?->user;
        $visit->update([
            'status' => VisitRequestStatus::Cancelled,
            'org_note' => filled($note) ? trim($note) : null,
        ]);

        $this->notifyPlatform('cancelled', $visit);
        if ($assignedUser !== null) {
            $assignedUser->notify(new OnSiteVisitNotification('cancelled', visitId: $visit->id));
        }
    }

    /** Whether this user can manage / follow up on this visit request in the organization. */
    public function canFollowUp(User $user, OnSiteVisitRequest $visit): bool
    {
        $organization = Organization::query()->find($visit->organization_id);
        $farm = $visit->farm;
        if (! $organization instanceof Organization) {
            return false;
        }

        if ($this->access->can($user, $organization, Permission::MembersManage)) {
            return true;
        }

        return $farm instanceof Farm
            && $this->access->canOnFarm($user, $farm, $visit->type->visitRequestPermission());
    }

    /** @return Collection<int, User> */
    public function owners(Organization $organization): Collection
    {
        return $organization->users()->where('users.is_active', true)->get()
            ->filter(fn (User $u) => $this->access->hasRole($u, $organization, Role::OrgOwner))
            ->values();
    }

    /** @return Collection<int, User> */
    private function orgPeople(OnSiteVisitRequest $visit): Collection
    {
        $organization = Organization::query()->find($visit->organization_id);
        $people = $organization ? $this->owners($organization) : collect();
        if ($visit->requested_by !== null && ($requester = User::query()->find($visit->requested_by)) !== null) {
            $people = $people->push($requester);
        }

        return $people->unique('id')->values();
    }

    private function notifyPlatform(string $event, OnSiteVisitRequest $visit): void
    {
        $admins = User::query()->where('is_platform_admin', true)->where('is_active', true)->get();
        if ($admins->isNotEmpty()) {
            Notification::send($admins, new OnSiteVisitNotification($event, visitId: $visit->id));
        }
    }
}

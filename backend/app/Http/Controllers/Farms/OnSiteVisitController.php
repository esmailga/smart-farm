<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Professionals\Enums\EngineerNeed;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Domains\Professionals\Enums\RequestUrgency;
use App\Domains\Professionals\Enums\VisitTimeSlot;
use App\Domains\Professionals\Models\VettedProfessional;
use App\Domains\Professionals\Services\OnSiteVisits;
use App\Domains\Tenancy\Models\Organization;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Field/web endpoint for requesting physical on-site visits from platform-provided
 * plant protection engineers or agricultural engineers right from a farm or health case page.
 */
class OnSiteVisitController extends Controller
{
    public function store(Request $request, Farm $farm, OnSiteVisits $visits): JsonResponse
    {
        Gate::authorize('view', $farm);
        /** @var Organization $organization */
        $organization = tenant();
        /** @var User $user */
        $user = $request->user();

        $data = $request->validate([
            'type' => ['required', Rule::enum(ProfessionalType::class)],
            'preferred_date' => ['required', 'date', 'after_or_equal:today'],
            'preferred_time' => ['required', Rule::enum(VisitTimeSlot::class)],
            'urgency' => ['required', Rule::enum(RequestUrgency::class)],
            'details' => ['required', 'string', 'max:5000'],
            'land_unit_id' => ['nullable', 'uuid'],
            'health_case_id' => ['nullable', 'uuid'],
            'preferred_professional_id' => ['nullable', 'uuid'],
            'needs' => ['nullable', 'array', 'max:10'],
            'needs.*' => [Rule::enum(EngineerNeed::class)],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'contact_phone' => ['nullable', 'string', 'max:40'],
        ]);

        $type = ProfessionalType::from($data['type']);
        $visit = $visits->submit($organization, $farm, $type, $data, $user);

        return response()->json([
            'id' => $visit->id,
            'message' => __('messages.visit_request_sent'),
        ], 201);
    }

    /**
     * Props for the web app's RequestVisitButton modal on a farm or health case page.
     *
     * @return array<string, mixed>|null
     */
    public static function propsFor(User $user, Farm $farm, ?HealthCase $case = null, bool $doctorOnly = false): ?array
    {
        $visits = app(OnSiteVisits::class);
        $canDoctor = $visits->canRequestOnFarm($user, $farm, ProfessionalType::Doctor)
            && $visits->farmHasAddOn($farm, ProfessionalType::Doctor);
        $canEngineer = ! $doctorOnly
            && $visits->canRequestOnFarm($user, $farm, ProfessionalType::Engineer)
            && $visits->farmHasAddOn($farm, ProfessionalType::Engineer);

        if (! $canDoctor && ! $canEngineer) {
            return null;
        }

        $units = LandUnit::query()->where('farm_id', $farm->id)->orderBy('name')->get(['id', 'name']);

        return [
            'url' => route('farms.on-site-visits.store', $farm),
            'can_doctor' => $canDoctor,
            'can_engineer' => $canEngineer,
            'default_date' => now($farm->timezone ?: config('app.timezone'))->addDay()->toDateString(),
            'contact_name' => $user->name,
            'contact_phone' => $user->phone ?? '',
            'health_case_id' => $case?->id,
            'health_case_ref' => $case?->reference(),
            'land_unit_id' => $case?->land_unit_id,
            'units' => $units->map(fn (LandUnit $u) => ['id' => $u->id, 'name' => $u->name])->values()->all(),
            'time_slots' => collect(VisitTimeSlot::cases())->map(fn (VisitTimeSlot $s) => ['value' => $s->value, 'label' => $s->getLabel()])->all(),
            'urgencies' => collect(RequestUrgency::cases())->map(fn (RequestUrgency $u) => ['value' => $u->value, 'label' => $u->getLabel()])->all(),
            'needs' => collect(EngineerNeed::cases())->map(fn (EngineerNeed $n) => ['value' => $n->value, 'label' => $n->getLabel()])->all(),
            'professionals' => [
                ProfessionalType::Doctor->value => $canDoctor
                    ? $visits->assignedProfessionalsForFarm($farm, ProfessionalType::Doctor)
                        ->map(fn (VettedProfessional $p) => ['id' => $p->id, 'name' => $p->user->name])->values()->all()
                    : [],
                ProfessionalType::Engineer->value => $canEngineer
                    ? $visits->assignedProfessionalsForFarm($farm, ProfessionalType::Engineer)
                        ->map(fn (VettedProfessional $p) => ['id' => $p->id, 'name' => $p->user->name])->values()->all()
                    : [],
            ],
        ];
    }
}

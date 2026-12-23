<?php

namespace App\Domains\Health\Services;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\Role;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Enums\PlantStatus;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Models\PlantStem;
use App\Domains\Farms\Services\LandUnitHierarchy;
use App\Domains\Health\Enums\ApplicationStatus;
use App\Domains\Health\Enums\CaseOutcome;
use App\Domains\Health\Enums\CasePriority;
use App\Domains\Health\Enums\CaseSeverity;
use App\Domains\Health\Enums\CaseSource;
use App\Domains\Health\Enums\CaseStatus;
use App\Domains\Health\Enums\CaseTarget;
use App\Domains\Health\Enums\DiagnosisConfidence;
use App\Domains\Health\Enums\DiagnosisStatus;
use App\Domains\Health\Enums\PrescriptionStatus;
use App\Domains\Health\Models\Diagnosis;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\HealthCaseExamination;
use App\Domains\Health\Models\HealthCondition;
use App\Domains\Health\Models\LabSample;
use App\Domains\Health\Models\Prescription;
use App\Domains\Health\Models\PrescriptionApplication;
use App\Domains\Health\Models\Symptom;
use App\Domains\Health\Notifications\CaseAssigned;
use App\Domains\Health\Notifications\CaseReported;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use App\Support\Uploads\ImageUploads;
use App\Support\Uploads\ImageUse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Opens health cases and records the doctor's work on them. Every change goes through
 * here so the case status follows the work: a new case is "new", an examination or
 * diagnosis moves it to "diagnosing" (prescriptions and follow-ups move it on later),
 * and closing records the outcome.
 */
class HealthCases
{
    /** Photos per report and per examination. */
    public const MAX_PHOTOS = 2;

    /** Largest file that can be picked in the panel; the browser shrinks it before sending. */
    public const MAX_PHOTO_KB = 10240;

    /** Largest file the report page sends, after it shrank the photo. */
    public const MAX_SENT_KB = 2048;

    public const MAX_PLANTS = 5000;

    public function __construct(
        private readonly AccessManager $access,
        private readonly LandUnitHierarchy $hierarchy,
        private readonly ImageUploads $images,
    ) {}

    /**
     * @param  array{target: string, plant_ids?: list<string>, land_unit_id?: string|null, symptom_ids?: list<string>,
     *     severity: string, priority?: string|null, description?: string|null, source?: string|null}  $data
     * @param  list<UploadedFile>  $photos
     */
    public function open(Farm $farm, User $by, array $data, array $photos = []): HealthCase
    {
        $target = CaseTarget::from($data['target']);
        [$plants, $unit] = $this->target($farm, $target, $data);
        $symptomIds = $this->symptomIds($farm, $data['symptom_ids'] ?? []);
        $stemIds = $this->stemIds($plants, $data['stem_ids'] ?? []);

        $stored = [];
        try {
            $case = DB::transaction(function () use ($farm, $by, $data, $target, $plants, $unit, $symptomIds, $stemIds, $photos, &$stored): HealthCase {
                // One number sequence per organization: serialise concurrent reports.
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['health_case_number:'.$farm->organization_id]);
                $number = (int) DB::table('health_cases')->where('organization_id', $farm->organization_id)->max('number') + 1;

                $case = HealthCase::query()->create([
                    'organization_id' => $farm->organization_id,
                    'farm_id' => $farm->id,
                    'number' => $number,
                    'target' => $target,
                    'land_unit_id' => $unit?->id,
                    'crop_id' => $this->cropOf($plants, $unit),
                    'source' => CaseSource::tryFrom((string) ($data['source'] ?? '')) ?? CaseSource::Report,
                    'status' => CaseStatus::Open,
                    'severity' => CaseSeverity::from($data['severity']),
                    'priority' => CasePriority::tryFrom((string) ($data['priority'] ?? '')) ?? CasePriority::Normal,
                    'description' => $data['description'] ?? null,
                    'opened_by' => $by->id,
                    'opened_at' => now(),
                ]);
                if ($plants->isNotEmpty()) {
                    $case->plants()->attach($plants->pluck('id')->all());
                }
                if ($stemIds !== []) {
                    $case->stems()->attach($stemIds);
                }
                foreach ($symptomIds as $symptomId) {
                    $case->symptoms()->create(['symptom_id' => $symptomId]);
                }
                $stored = $this->storePhotos($case, null, $photos, $by);

                return $case;
            });
        } catch (\Throwable $e) {
            $this->forget($stored);
            throw $e;
        }

        $recipients = $this->staff($farm)->reject(fn (User $u) => $u->id === $by->id);
        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, new CaseReported($case->id));
        }

        return $case;
    }

    /**
     * Stems named on a report must stand on the reported mats.
     *
     * @param  Collection<int, Plant>  $plants
     * @param  list<string>  $stemIds
     * @return list<string>
     */
    private function stemIds(Collection $plants, array $stemIds): array
    {
        $stemIds = array_values(array_unique($stemIds));
        if ($stemIds === []) {
            return [];
        }
        $found = PlantStem::query()->whereIn('id', $stemIds)->whereIn('plant_id', $plants->pluck('id'))->standing()->pluck('id')->all();
        if (count($found) !== count($stemIds)) {
            throw ValidationException::withMessages(['stem_ids' => __('messages.stem_not_on_plants')]);
        }

        return $stemIds;
    }

    /**
     * @param  array{examined_on: string, severity: string, percent_affected?: int|null, notes?: string|null, symptom_ids?: list<string>}  $data
     * @param  list<UploadedFile>  $photos
     */
    public function examine(HealthCase $case, User $by, array $data, array $photos = []): HealthCaseExamination
    {
        $farm = $this->farm($case);
        $symptomIds = $this->symptomIds($farm, $data['symptom_ids'] ?? []);
        $stored = [];
        try {
            return DB::transaction(function () use ($case, $by, $data, $symptomIds, $photos, &$stored): HealthCaseExamination {
                $exam = $case->examinations()->create([
                    'examined_on' => $data['examined_on'],
                    'severity' => CaseSeverity::from($data['severity']),
                    'percent_affected' => $data['percent_affected'] ?? null,
                    'notes' => $data['notes'] ?? null,
                    'examined_by' => $by->id,
                ]);
                foreach ($symptomIds as $symptomId) {
                    $case->symptoms()->create(['symptom_id' => $symptomId, 'health_case_examination_id' => $exam->id]);
                }
                $stored = $this->storePhotos($case, $exam, $photos, $by);

                $case->severity = $exam->severity;
                $this->advance($case, CaseStatus::Diagnosing);
                $this->assignIfNobody($case, $by);
                $case->save();

                return $exam;
            });
        } catch (\Throwable $e) {
            $this->forget($stored);
            throw $e;
        }
    }

    public function diagnose(HealthCase $case, User $by, string $conditionId, DiagnosisConfidence $confidence, ?string $notes = null, bool $confirmed = false): Diagnosis
    {
        $farm = $this->farm($case);
        $condition = HealthCondition::query()->visibleCatalogue($farm->organization_id)
            ->where(fn ($q) => $q->where('health_conditions.id', $conditionId)->orWhere('health_conditions.base_id', $conditionId))
            ->first();
        if ($condition === null) {
            throw ValidationException::withMessages(['health_condition_id' => __('messages.condition_not_found')]);
        }
        if ($case->diagnoses()->where('health_condition_id', $condition->rootId())->where('status', '!=', DiagnosisStatus::RuledOut->value)->exists()) {
            throw ValidationException::withMessages(['health_condition_id' => __('messages.diagnosis_exists')]);
        }

        return DB::transaction(function () use ($case, $by, $condition, $confidence, $notes, $confirmed): Diagnosis {
            $diagnosis = $case->diagnoses()->create([
                'health_condition_id' => $condition->rootId(),
                'confidence' => $confidence,
                'status' => $confirmed ? DiagnosisStatus::Confirmed : DiagnosisStatus::Provisional,
                'notes' => $notes,
                'diagnosed_by' => $by->id,
                'decided_by' => $confirmed ? $by->id : null,
                'decided_at' => $confirmed ? now() : null,
            ]);
            $this->advance($case, CaseStatus::Diagnosing);
            $this->assignIfNobody($case, $by);
            $case->save();

            return $diagnosis;
        });
    }

    /** Confirm a provisional diagnosis or rule it out. */
    public function decide(Diagnosis $diagnosis, User $by, DiagnosisStatus $status, ?string $note = null): Diagnosis
    {
        if ($status === DiagnosisStatus::Provisional) {
            throw new \InvalidArgumentException('A decision confirms or rules out.');
        }
        $diagnosis->fill([
            'status' => $status,
            'decided_by' => $by->id,
            'decided_at' => now(),
            'notes' => $note !== null && $note !== '' ? trim(($diagnosis->notes ? $diagnosis->notes."\n" : '').$note) : $diagnosis->notes,
        ])->save();

        return $diagnosis;
    }

    /** @param array{sample_type: string, collected_on: string, lab_name?: string|null, reference?: string|null, sent_on?: string|null, diagnosis_id?: string|null} $data */
    public function addLabSample(HealthCase $case, User $by, array $data): LabSample
    {
        $this->checkDiagnosis($case, $data['diagnosis_id'] ?? null);

        return DB::transaction(function () use ($case, $by, $data): LabSample {
            $sample = $case->labSamples()->create([...$data, 'created_by' => $by->id]);
            $this->advance($case, CaseStatus::Diagnosing);
            $case->save();

            return $sample;
        });
    }

    /** @param array{result_on: string, result: string|null} $data */
    public function recordLabResult(LabSample $sample, array $data): LabSample
    {
        $sample->fill(['result_on' => $data['result_on'], 'result' => $data['result'] ?? null])->save();

        return $sample;
    }

    public function assign(HealthCase $case, ?string $doctorId, ?CasePriority $priority = null): HealthCase
    {
        $farm = $this->farm($case);
        if ($doctorId !== null && ! $this->doctors($farm)->contains('id', $doctorId)) {
            throw ValidationException::withMessages(['assigned_to' => __('messages.not_a_doctor')]);
        }
        // The owner may have taken "manage health cases" away from this doctor: they stay in the
        // list, but the case can't go to them until it is given back.
        if ($doctorId !== null && ! $this->canWorkCases((string) $doctorId, $farm)) {
            throw ValidationException::withMessages(['assigned_to' => __('messages.doctor_cannot_work_cases')]);
        }
        $changed = $doctorId !== null && $doctorId !== $case->assigned_to;
        $case->assigned_to = $doctorId;
        if ($priority !== null) {
            $case->priority = $priority;
        }
        $case->save();

        if ($changed && $doctorId !== auth()->id()) {
            User::query()->find($doctorId)?->notify(new CaseAssigned($case->id));
        }

        return $case;
    }

    public function close(HealthCase $case, User $by, CaseOutcome $outcome, ?string $note = null): HealthCase
    {
        $case->fill([
            'status' => CaseStatus::Closed,
            'outcome' => $outcome,
            'closing_note' => $note,
            'closed_by' => $by->id,
            'closed_at' => now(),
        ])->save();
        $this->releasePlants($case);
        $this->stopTreatment($case);

        return $case;
    }

    public function reopen(HealthCase $case): HealthCase
    {
        $case->fill([
            'status' => $this->statusBeforeTreatment($case),
            'outcome' => null, 'closing_note' => null, 'closed_by' => null, 'closed_at' => null,
        ])->save();

        return $case;
    }

    /** The treatment was called off before anything was applied: the case and its plants go back to how they were. */
    public function treatmentCalledOff(HealthCase $case): void
    {
        if (! $case->status->isActive()) {
            return;
        }
        $case->fill(['status' => $this->statusBeforeTreatment($case)])->save();
        $this->releasePlants($case);
    }

    private function statusBeforeTreatment(HealthCase $case): CaseStatus
    {
        return $case->diagnoses()->exists() || $case->examinations()->exists() ? CaseStatus::Diagnosing : CaseStatus::Open;
    }

    /** Whether this doctor may work on the farm's cases (examine, diagnose, prescribe). */
    public function canWorkCases(string $userId, Farm $farm): bool
    {
        $user = User::query()->find($userId);

        return $user instanceof User && $this->access->canOnFarm($user, $farm, Permission::HealthCasesManage);
    }

    /**
     * Agricultural doctors of this farm (staff or consultants), for assigning cases.
     *
     * @return Collection<int, User>
     */
    public function doctors(Farm $farm): Collection
    {
        return $this->members($farm, fn (User $u, Organization $o) => $this->access->inOrganization(
            $o, fn () => $u->hasRole(Role::AgriDoctor->value), $u,
        ));
    }

    /**
     * Who hears about a new case: doctors and farm managers of the farm.
     *
     * @return Collection<int, User>
     */
    public function staff(Farm $farm): Collection
    {
        return $this->members($farm, fn (User $u, Organization $o) => $this->access->can($u, $o, Permission::HealthCasesManage)
            || ($this->access->can($u, $o, Permission::HealthCasesView) && ($this->access->can($u, $o, Permission::FarmsManage)
                || $this->access->inOrganization($o, fn () => $u->hasRole(Role::AgriEngineer->value), $u))));
    }

    /** Applications not done yet are cancelled with their tasks; the follow-up is done. */
    private function stopTreatment(HealthCase $case): void
    {
        $prescriptionIds = Prescription::query()->withoutGlobalScopes()->where('health_case_id', $case->id)->pluck('id');
        $pending = PrescriptionApplication::query()->whereIn('prescription_id', $prescriptionIds)
            ->where('status', ApplicationStatus::Pending->value)->get();
        foreach ($pending as $application) {
            $application->update(['status' => ApplicationStatus::Cancelled]);
        }
        Task::query()->withoutGlobalScopes()->whereIn('id', $pending->pluck('task_id')->filter())
            ->where('status', TaskStatus::Open->value)->update(['status' => TaskStatus::Cancelled]);
        Prescription::query()->withoutGlobalScopes()->whereIn('id', $prescriptionIds)->where('status', PrescriptionStatus::Signed->value)
            ->update(['status' => PrescriptionStatus::Completed]);
        Task::query()->withoutGlobalScopes()->where('organization_id', $case->organization_id)
            ->where('source_key', "prescription_follow_up:{$case->id}")->where('status', TaskStatus::Open->value)
            ->update(['status' => TaskStatus::Done, 'completed_at' => now()]);
    }

    /** Plants under treatment for this case only go back to healthy when it closes or its treatment is called off. */
    private function releasePlants(HealthCase $case): void
    {
        $plantIds = $case->plants()->pluck('plants.id');
        if ($plantIds->isEmpty()) {
            return;
        }
        $stillTreated = DB::table('health_case_plants')->join('health_cases', 'health_cases.id', '=', 'health_case_plants.health_case_id')
            ->whereIn('health_case_plants.plant_id', $plantIds)->where('health_cases.id', '!=', $case->id)
            ->whereNull('health_cases.deleted_at')->whereIn('health_cases.status', [CaseStatus::Treating->value, CaseStatus::Monitoring->value])
            ->pluck('health_case_plants.plant_id');
        Plant::query()->withoutGlobalScopes()->whereIn('id', $plantIds->diff($stillTreated))
            ->where('status', PlantStatus::UnderTreatment->value)->update(['status' => PlantStatus::Healthy->value]);
    }

    /** Statuses only move forward here; closing and reopening are explicit. */
    public function advance(HealthCase $case, CaseStatus $to): void
    {
        $order = [CaseStatus::Open, CaseStatus::Diagnosing, CaseStatus::Treating, CaseStatus::Monitoring];
        $current = array_search($case->status, $order, true);
        $next = array_search($to, $order, true);
        if ($current !== false && $next !== false && $next > $current) {
            $case->status = $to;
        }
    }

    /** @return array{0: Collection<int, Plant>, 1: LandUnit|null} */
    private function target(Farm $farm, CaseTarget $target, array $data): array
    {
        if ($target === CaseTarget::Plants) {
            $ids = array_values(array_unique($data['plant_ids'] ?? []));
            if ($ids === [] || count($ids) > self::MAX_PLANTS) {
                throw ValidationException::withMessages(['plant_ids' => __('messages.case_plants_required', ['max' => self::MAX_PLANTS])]);
            }
            $plants = Plant::query()->withoutGlobalScopes()->where('farm_id', $farm->id)->whereNull('deleted_at')->whereIn('id', $ids)->get();
            if ($plants->count() !== count($ids)) {
                throw ValidationException::withMessages(['plant_ids' => __('messages.harvest_plants_not_found')]);
            }
            $units = $plants->pluck('land_unit_id')->unique();
            $unit = $units->count() === 1 && $units->first() !== null
                ? LandUnit::query()->withoutGlobalScopes()->find($units->first())
                : null;

            return [$plants, $unit];
        }

        $unit = LandUnit::query()->withoutGlobalScopes()->where('farm_id', $farm->id)->whereNull('deleted_at')
            ->find($data['land_unit_id'] ?? null);
        if ($unit === null) {
            throw ValidationException::withMessages(['land_unit_id' => __('messages.case_area_required')]);
        }

        return [collect(), $unit];
    }

    /** The crop of the plants, or the most common crop in the area. */
    private function cropOf(Collection $plants, ?LandUnit $unit): ?string
    {
        if ($plants->isNotEmpty()) {
            return $plants->pluck('crop_id')->filter()->countBy()->sortDesc()->keys()->first();
        }
        if ($unit === null) {
            return null;
        }
        $planted = Plant::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->whereIn('land_unit_id', $this->hierarchy->descendantIds($unit))->whereNotNull('crop_id')
            ->selectRaw('crop_id, COUNT(*) AS n')->groupBy('crop_id')->orderByDesc('n')->value('crop_id');

        return $planted ?? $this->sownCrop($unit);
    }

    /** The crop chosen for the area itself, or else the most common one inside it, or else the one of the area around it. */
    private function sownCrop(LandUnit $unit): ?string
    {
        if ($unit->crop_id !== null) {
            return $unit->crop_id;
        }
        $units = LandUnit::query()->withoutGlobalScopes()->where('farm_id', $unit->farm_id)->whereNull('deleted_at')->get(['id', 'parent_id', 'crop_id'])->keyBy('id');
        $inside = $units->only($this->hierarchy->descendantIds($unit))->pluck('crop_id')->filter()->countBy()->sortDesc()->keys()->first();
        for ($around = $units->get($unit->parent_id); $inside === null && $around !== null; $around = $units->get($around->parent_id)) {
            $inside = $around->crop_id;
        }

        return $inside;
    }

    /**
     * Known symptoms (root ids) the organization can see.
     *
     * @return list<string>
     */
    private function symptomIds(Farm $farm, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return [];
        }
        $known = Symptom::query()->visibleCatalogue($farm->organization_id)->get()
            ->map(fn (Symptom $s) => $s->rootId())->flip();
        $unknown = array_filter($ids, fn (string $id) => ! $known->has($id));
        if ($unknown !== []) {
            throw ValidationException::withMessages(['symptom_ids' => __('messages.symptom_not_found')]);
        }

        return $ids;
    }

    private function checkDiagnosis(HealthCase $case, ?string $diagnosisId): void
    {
        if ($diagnosisId !== null && ! $case->diagnoses()->whereKey($diagnosisId)->exists()) {
            throw ValidationException::withMessages(['diagnosis_id' => __('messages.condition_not_found')]);
        }
    }

    private function assignIfNobody(HealthCase $case, User $by): void
    {
        if ($case->assigned_to === null) {
            $case->assigned_to = $by->id;
        }
    }

    /**
     * @param  list<UploadedFile>  $photos
     * @return list<array{0: string, 1: string}> stored [disk, path]
     */
    private function storePhotos(HealthCase $case, ?HealthCaseExamination $exam, array $photos, User $by): array
    {
        if (count($photos) > self::MAX_PHOTOS) {
            throw ValidationException::withMessages(['photos' => __('messages.too_many_photos', ['count' => self::MAX_PHOTOS])]);
        }
        $stored = [];
        foreach ($this->images->store($photos, "case-photos/{$case->organization_id}/{$case->id}", ImageUse::CasePhoto, $by, 'photos', $this->farm($case)) as $image) {
            $stored[] = [$image->disk, $image->path];
            $case->photos()->create([
                'health_case_examination_id' => $exam?->id, 'disk' => $image->disk, 'path' => $image->path,
                'mime' => $image->mime, 'size' => $image->size, 'uploaded_by' => $by->id,
            ]);
        }

        return $stored;
    }

    /** @param list<array{0: string, 1: string}> $stored */
    private function forget(array $stored): void
    {
        foreach ($stored as [$disk, $path]) {
            Storage::disk($disk)->delete($path);
        }
    }

    private function farm(HealthCase $case): Farm
    {
        return Farm::query()->withoutGlobalScopes()->findOrFail($case->farm_id);
    }

    /**
     * @param  callable(User, Organization): bool  $filter
     * @return Collection<int, User>
     */
    private function members(Farm $farm, callable $filter): Collection
    {
        /** @var Organization $organization */
        $organization = Organization::query()->findOrFail($farm->organization_id);

        return $organization->users()->where('users.is_active', true)->orderBy('users.name')->get()
            ->filter(fn (User $user) => $user->canAccessTenant($organization) && $filter($user, $organization) && $this->access->canAccessFarm($user, $farm))
            ->values();
    }
}

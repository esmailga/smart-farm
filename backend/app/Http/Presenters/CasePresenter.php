<?php

namespace App\Http\Presenters;

use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Models\PlantStem;
use App\Domains\Health\Models\Diagnosis;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\HealthCaseExamination;
use App\Domains\Health\Models\HealthCasePhoto;
use App\Domains\Health\Models\HealthCaseSymptom;
use App\Domains\Health\Models\LabSample;
use App\Domains\Health\Services\KnowledgeBase;
use App\Models\User;
use Illuminate\Support\Collection;

/** Health cases as the web app shows them (list rows and the case page). */
class CasePresenter
{
    /** Plants listed on the case page at most (the count is always given). */
    public const PLANTS_SHOWN = 60;

    public function __construct(
        private readonly KnowledgeBase $knowledge,
        private readonly CropCatalogue $catalogue,
    ) {}

    /** @return array<string, mixed> */
    public function row(HealthCase $case): array
    {
        $crop = $case->crop_id ? $this->catalogue->byId($case->organization_id)->get($case->crop_id) : null;

        return [
            'id' => $case->id,
            'reference' => $case->reference(),
            'status' => ['value' => $case->status->value, 'label' => $case->status->getLabel()],
            'severity' => ['value' => $case->severity->value, 'label' => $case->severity->getLabel()],
            'urgent' => $case->priority->value === 'urgent',
            'opened_at' => $case->opened_at->toIso8601String(),
            'place' => $case->landUnit?->name,
            'plant_count' => (int) ($case->plants_count ?? $case->plants()->count()),
            'crop' => $crop ? ['code' => $crop['code'], 'name' => $crop['name'], 'image_url' => $crop['image_url']] : null,
            'diagnoses' => $case->diagnoses
                ->filter(fn (Diagnosis $d) => $d->status->value !== 'ruled_out')
                ->map(fn (Diagnosis $d) => $this->conditionName($case, $d->health_condition_id))->values()->all(),
            'url' => route('farms.cases.show', [$case->farm_id, $case->id]),
        ];
    }

    /** @return array<string, mixed> */
    public function full(HealthCase $case): array
    {
        $case->loadMissing(['symptoms', 'photos', 'examinations.examiner', 'diagnoses.doctor', 'labSamples', 'opener', 'doctor', 'landUnit']);
        $symptoms = $this->knowledge->symptoms($case->organization_id, withInactive: true);
        $symptom = fn (HealthCaseSymptom $s) => [
            'id' => $s->symptom_id,
            'name' => $symptoms->get($s->symptom_id)?->name ?? '—',
            'part' => $symptoms->get($s->symptom_id)?->affected_part->getLabel(),
        ];
        $photo = fn (HealthCasePhoto $p) => ['id' => $p->id, 'url' => route('farms.case-photos.show', [$case->farm_id, $p->id])];
        $plants = $case->plants()->orderBy('tag_code')->limit(self::PLANTS_SHOWN)->get(['plants.id', 'plants.tag_code', 'plants.farm_id']);

        return [
            ...$this->row($case),
            'target' => $case->target->value,
            'priority' => ['value' => $case->priority->value, 'label' => $case->priority->getLabel()],
            'source' => $case->source->getLabel(),
            'description' => $case->description,
            'opened_by' => $this->person($case->opener),
            'doctor' => $this->person($case->doctor),
            'outcome' => $case->outcome?->getLabel(),
            'closing_note' => $case->closing_note,
            'closed_at' => $case->closed_at?->toIso8601String(),
            'plants' => $plants->map(fn (Plant $p) => [
                'id' => $p->id, 'tag_code' => $p->tag_code,
                'url' => route('farms.plants.show', ['farm' => $case->farm_id, 'plant' => $p->id]),
            ])->all(),
            'stems' => $case->stems()->with('plant:id,tag_code')->get()->map(fn (PlantStem $s) => $s->plant->tag_code.' · '.$s->label())->all(),
            'reported_symptoms' => $case->symptoms->whereNull('health_case_examination_id')->map($symptom)->values()->all(),
            'reported_photos' => $case->photos->whereNull('health_case_examination_id')->map($photo)->values()->all(),
            'examinations' => $case->examinations->map(fn (HealthCaseExamination $e) => [
                'id' => $e->id,
                'examined_on' => $e->examined_on->toDateString(),
                'severity' => $e->severity->getLabel(),
                'percent_affected' => $e->percent_affected,
                'notes' => $e->notes,
                'by' => $this->person($e->examiner),
                'symptoms' => $case->symptoms->where('health_case_examination_id', $e->id)->map($symptom)->values()->all(),
                'photos' => $case->photos->where('health_case_examination_id', $e->id)->map($photo)->values()->all(),
            ])->all(),
            'diagnosis_list' => $case->diagnoses->map(fn (Diagnosis $d) => [
                'id' => $d->id,
                'condition' => $this->conditionName($case, $d->health_condition_id),
                'status' => ['value' => $d->status->value, 'label' => $d->status->getLabel()],
                'confidence' => $d->confidence->getLabel(),
                'notes' => $d->notes,
                'by' => $this->person($d->doctor),
                'at' => $d->created_at?->toIso8601String(),
            ])->all(),
            'lab_samples' => $case->labSamples->map(fn (LabSample $s) => [
                'id' => $s->id,
                'sample_type' => $s->sample_type->getLabel(),
                'collected_on' => $s->collected_on->toDateString(),
                'lab_name' => $s->lab_name,
                'result_on' => $s->result_on?->toDateString(),
                'result' => $s->result,
            ])->all(),
        ];
    }

    public function conditionName(HealthCase $case, string $conditionId): string
    {
        return $this->knowledge->conditions($case->organization_id)->get($conditionId)?->name
            ?? $this->knowledge->conditionName($conditionId, $case->organization_id);
    }

    /** @return array{name: string}|null */
    private function person(?User $user): ?array
    {
        return $user ? ['name' => $user->name] : null;
    }

    /**
     * Symptoms for the report form, grouped by plant part; the crop's own symptoms come first.
     *
     * @return list<array{part: string, symptoms: list<array{id: string, name: string, likely: bool}>}>
     */
    public function symptomGroups(string $organizationId, ?string $cropId): array
    {
        $likely = collect($this->knowledge->symptomOptionsByPart($organizationId, $cropId))
            ->flatMap(fn (array $items) => array_keys($items))->flip();
        $all = $this->knowledge->symptoms($organizationId);
        $filtered = $cropId !== null && $likely->count() < $all->count();

        return $all->groupBy(fn ($s) => $s->affected_part->value, preserveKeys: true)
            ->map(fn (Collection $items) => [
                'part' => $items->first()->affected_part->getLabel(),
                'symptoms' => $items->sortBy('sort')->map(fn ($s, $id) => [
                    'id' => $id, 'name' => $s->name, 'likely' => ! $filtered || $likely->has($id),
                ])->values()->all(),
            ])->values()->all();
    }
}

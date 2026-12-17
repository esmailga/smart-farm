<?php

namespace App\Domains\Farms\Services;

use App\Domains\Calendar\Models\StageObservation;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Enums\PlantStatus;
use App\Domains\Farms\Enums\StemRemovalReason;
use App\Domains\Farms\Models\Desuckering;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Models\PlantNote;
use App\Domains\Farms\Models\PlantStem;
use App\Domains\Fertilization\Models\FertilizerApplicationArea;
use App\Domains\Harvest\Models\FruitCount;
use App\Domains\Health\Services\FieldHistory;
use App\Domains\Inventory\Models\Harvest;
use App\Domains\Inventory\Models\HarvestLot;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\Activitylog\Models\Activity;

/**
 * Everything that happened to one plant, newest first: when it was added, changes to it
 * (alone or with other plants), growth stages, harvests (of the plant or its whole area),
 * fertilizer applied to its section, health cases and tasks on it or its area, and the
 * notes and photos people added.
 */
class PlantTimeline
{
    /** Plant attributes shown in the history; others (sync fields, ids) are left out. */
    private const FIELDS = [
        'status', 'health_score', 'land_unit_id', 'crop_id', 'crop_variety_id', 'rootstock_id', 'location',
        'planted_at', 'height_cm', 'canopy_diameter_cm', 'trunk_circumference_cm', 'row_no', 'position_no', 'source', 'notes',
    ];

    public function __construct(private readonly CropCatalogue $catalogue, private readonly FieldHistory $history) {}

    /** @return list<array<string, mixed>> */
    public function for(Plant $plant, int $limit = 300): array
    {
        $farm = Farm::query()->withoutGlobalScopes()->findOrFail($plant->farm_id);
        $units = LandUnit::query()->withoutGlobalScopes()->withTrashed()->where('farm_id', $farm->id)->pluck('name', 'id');
        $crops = $this->catalogue->byId($plant->organization_id);

        $entries = collect()
            ->concat($this->changes($plant, $units, $crops))
            ->concat($this->stages($plant))
            ->concat($this->harvests($plant, $units, $crops))
            ->concat($this->fertilizer($plant, $units))
            ->concat($this->fruitCounts($plant))
            ->concat($this->notes($plant))
            ->concat($this->stems($plant))
            ->concat($this->fromFieldHistory($plant));

        return $entries
            ->sortBy([fn ($a, $b) => strcmp($b['date'], $a['date']), fn ($a, $b) => strcmp($b['at'], $a['at'])])
            ->take($limit)->values()->all();
    }

    /** Created / updated entries of the plant itself, plus bulk actions and moves that included it. */
    private function changes(Plant $plant, Collection $units, Collection $crops): Collection
    {
        $own = Activity::query()
            ->where('subject_type', $plant->getMorphClass())->where('subject_id', $plant->id)
            ->whereIn('event', ['created', 'updated'])
            ->with('causer')->get();
        $bulk = Activity::query()
            ->where('subject_type', (new Farm)->getMorphClass())->where('subject_id', $plant->farm_id)
            ->whereIn('event', ['plants_bulk_status', 'plants_bulk_land_unit', 'plants_bulk_crop', 'plants_moved'])
            ->whereRaw("properties->'ids' @> ?::jsonb", [json_encode([$plant->id])])
            ->with('causer')->get();

        $entries = collect();
        foreach ($own as $activity) {
            if ($activity->event === 'created') {
                $entries->push($this->entry('added', $activity->created_at, $activity, [
                    'planted_at' => $plant->planted_at?->toDateString(),
                ]));

                continue;
            }
            $new = (array) ($activity->properties['attributes'] ?? []);
            $old = (array) ($activity->properties['old'] ?? []);
            $changes = [];
            foreach (self::FIELDS as $field) {
                if (! array_key_exists($field, $new)) {
                    continue;
                }
                $changes[] = [
                    'field' => $field,
                    'from' => $this->format($field, $old[$field] ?? null, $units, $crops, $plant),
                    'to' => $this->format($field, $new[$field], $units, $crops, $plant),
                ];
            }
            if ($changes !== []) {
                $entries->push($this->entry('changed', $activity->created_at, $activity, ['changes' => $changes]));
            }
        }
        foreach ($bulk as $activity) {
            $p = $activity->properties;
            $changes = match ($activity->event) {
                'plants_bulk_status' => [['field' => 'status', 'from' => null, 'to' => $this->format('status', $p['status'] ?? null, $units, $crops, $plant)]],
                'plants_bulk_land_unit' => [['field' => 'land_unit_id', 'from' => null, 'to' => $this->format('land_unit_id', $p['land_unit_id'] ?? null, $units, $crops, $plant)]],
                'plants_bulk_crop' => array_values(array_filter([
                    ['field' => 'crop_id', 'from' => null, 'to' => $this->format('crop_id', $p['crop_id'] ?? null, $units, $crops, $plant)],
                    ! empty($p['crop_variety_id']) ? ['field' => 'crop_variety_id', 'from' => null, 'to' => $this->variety($crops, $p['crop_id'] ?? null, $p['crop_variety_id'])] : null,
                ])),
                default => [['field' => 'location', 'from' => null, 'to' => null]],
            };
            $entries->push($this->entry('changed', $activity->created_at, $activity, ['changes' => $changes, 'with_others' => count($p['ids'] ?? []) - 1]));
        }

        return $entries;
    }

    private function stages(Plant $plant): Collection
    {
        return StageObservation::query()->withoutGlobalScopes()
            ->whereHas('plants', fn ($q) => $q->whereKey($plant->id))
            ->with(['stage', 'creator'])->get()
            ->map(fn (StageObservation $o) => [
                'id' => 'stage-'.$o->id,
                'type' => 'stage',
                'date' => $o->observed_on->toDateString(),
                'at' => $o->created_at?->toIso8601String() ?? '',
                'by' => $o->creator?->name,
                'stage' => $o->stage->name,
                'deviation_days' => $o->deviation_days,
                'expected_from' => $o->expected_from?->toDateString(),
                'expected_to' => $o->expected_to?->toDateString(),
                'with_others' => max(0, $o->plant_count - 1),
                'body' => $o->notes,
            ]);
    }

    /** Harvests that named this plant, and whole-area harvests of its area (or an area containing it) for its crop. */
    private function harvests(Plant $plant, Collection $units, Collection $crops): Collection
    {
        $ancestors = $this->ancestors($plant->land_unit_id);
        $harvests = Harvest::query()->withoutGlobalScopes()->whereNull('deleted_at')->whereNull('cancelled_at')
            ->where(function ($q) use ($plant, $ancestors) {
                $q->whereIn('id', DB::table('harvest_plants')->where('plant_id', $plant->id)->select('harvest_id'));
                if ($ancestors !== [] && $plant->crop_id) {
                    $q->orWhere(fn ($q) => $q->whereIn('land_unit_id', $ancestors)->where('crop_id', $plant->crop_id)
                        ->whereNotExists(fn ($q) => $q->from('harvest_plants')->whereColumn('harvest_plants.harvest_id', 'harvests.id')));
                }
            })
            ->withExists('plants as named_plants')
            ->with(['lots.grade', 'creator'])->get();

        return $harvests->map(fn (Harvest $h) => [
            'id' => 'harvest-'.$h->id,
            'type' => 'harvest',
            'date' => $h->harvested_on->toDateString(),
            'at' => $h->created_at?->toIso8601String() ?? '',
            'by' => $h->creator?->name,
            'crop' => $this->format('crop_id', $h->crop_id, $units, $crops, $plant),
            'area' => ! $h->named_plants && $h->land_unit_id ? ($units[$h->land_unit_id] ?? null) : null,
            'with_others' => $h->named_plants ? max(0, $h->plant_count - 1) : 0,
            'lots' => $h->lots->map(fn (HarvestLot $lot) => [
                'code' => $lot->code, 'grade' => $lot->grade?->name, 'quantity' => (float) $lot->quantity, 'unit' => $lot->unit,
            ])->values()->all(),
            'body' => $h->notes,
        ]);
    }

    /** Fruit counted on this plant, alone or as one of the sample plants of an area count. */
    private function fruitCounts(Plant $plant): Collection
    {
        $own = FruitCount::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('plant_id', $plant->id)->with('creator')->get();
        $sampled = FruitCount::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->join('fruit_count_samples as s', 's.fruit_count_id', '=', 'fruit_counts.id')->where('s.plant_id', $plant->id)
            ->select('fruit_counts.*', 's.count as plant_count')->with('creator')->get();

        return $own->concat($sampled)->map(fn (FruitCount $c) => [
            'id' => 'fruit-'.$c->id,
            'type' => 'fruit_count',
            'date' => $c->counted_on->toDateString(),
            'at' => $c->created_at?->toIso8601String() ?? '',
            'by' => $c->creator?->name,
            'stage' => $c->stage->getLabel(),
            'method' => $c->method->getLabel(),
            'count' => (int) (array_key_exists('plant_count', $c->getAttributes()) ? $c->getAttributes()['plant_count'] : $c->count),
            'sampled' => $c->plant_id === null,
            'body' => $c->notes,
        ]);
    }

    /** Fertilizer applied to the plant's section (or a section containing it), or to the whole farm. */
    private function fertilizer(Plant $plant, Collection $units): Collection
    {
        $ancestors = $this->ancestors($plant->land_unit_id);
        $areas = FertilizerApplicationArea::query()
            ->where(fn ($q) => $q->whereNull('land_unit_id')->when($ancestors !== [], fn ($q) => $q->orWhereIn('land_unit_id', $ancestors)))
            ->whereHas('application', fn ($q) => $q->withoutGlobalScopes()->whereNull('deleted_at')->where('farm_id', $plant->farm_id))
            ->with(['application' => fn ($q) => $q->withoutGlobalScopes()->with(['item', 'plan', 'creator'])])
            ->get();

        return $areas
            ->filter(fn (FertilizerApplicationArea $area) => ! $area->application->plan || ! $plant->crop_id || $area->application->plan->crop_id === $plant->crop_id)
            ->map(fn (FertilizerApplicationArea $area) => [
                'id' => 'fertilizer-'.$area->id,
                'type' => 'fertilizer',
                'date' => $area->application->applied_on->toDateString(),
                'at' => $area->application->created_at?->toIso8601String() ?? '',
                'by' => $area->application->creator?->name,
                'item' => $area->application->item?->name,
                'method' => $area->application->method->getLabel(),
                'area' => $area->land_unit_id ? ($units[$area->land_unit_id] ?? null) : null,
                'quantity' => (float) $area->quantity,
                'unit' => $area->unit,
                'plan' => $area->application->plan?->name,
                'body' => $area->application->notes,
            ])->values();
    }

    /** Health cases on the plant or its area (with the treatments given), tasks in its area, and waterings. */
    private function fromFieldHistory(Plant $plant): Collection
    {
        $types = ['treatments' => 'treatment', 'tasks' => 'task', 'irrigation' => 'watering'];

        return collect($this->history->forPlant($plant, array_keys($types)))
            // The irrigation plan and equipment are shown on the case page, not in the tree's dated history.
            ->flatMap(fn (array $category, string $key) => collect($category['entries'])->filter(fn (array $entry) => ! isset($entry['kind']))->map(fn (array $entry) => [
                'id' => $types[$key].'-'.$entry['key'],
                'type' => $types[$key],
                'date' => $entry['date'],
                'at' => $entry['at'] ?? '',
                'by' => $entry['by'],
                'title' => $entry['title'],
                'details' => $entry['details'],
                'area' => $entry['area'],
                'applications' => $entry['applications'] ?? [],
                'body' => $entry['body'],
            ]))->values();
    }

    private function notes(Plant $plant): Collection
    {
        $user = auth()->user();

        return PlantNote::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('plant_id', $plant->id)
            ->with(['photos', 'author'])->get()
            ->map(fn (PlantNote $note) => [
                'id' => 'note-'.$note->id,
                'note_id' => $note->id,
                'type' => 'note',
                'date' => $note->observed_on->toDateString(),
                'at' => $note->created_at?->toIso8601String() ?? '',
                'by' => $note->author?->name,
                'body' => $note->body,
                'photos' => $note->photos->map(fn ($photo) => [
                    'id' => $photo->id,
                    'url' => route('farms.plant-photos.show', ['farm' => $plant->farm_id, 'photo' => $photo->id]),
                ])->values()->all(),
                'can_delete' => $user instanceof User && Gate::forUser($user)->allows('delete', $note),
            ]);
    }

    /**
     * Banana mats: stems appearing, bunches emerging, stems cut or lost, and desuckering rounds.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function stems(Plant $plant): Collection
    {
        $entries = collect();
        $stems = PlantStem::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('plant_id', $plant->id)->with('creator')->get();
        $make = fn (PlantStem $stem, string $key, CarbonInterface $on, string $text, ?string $body = null) => [
            'id' => 'stem-'.$key.'-'.$stem->id,
            'type' => 'stem',
            'date' => $on->toDateString(),
            'at' => $stem->created_at?->toIso8601String() ?? '',
            'by' => $key === 'added' ? $stem->creator?->name : null,
            'text' => $text,
            'body' => $body,
        ];

        foreach ($stems as $stem) {
            $name = __('messages.stem_number', ['number' => $stem->number]);
            $added = $stem->appeared_on ?? $stem->created_at;
            if ($added !== null) {
                $entries->push($make($stem, 'added', $added, $stem->sucker_type
                    ? __('messages.stem_history_added_type', ['stem' => $name, 'type' => $stem->sucker_type->getLabel()])
                    : __('messages.stem_history_added', ['stem' => $name]), $stem->notes));
            }
            if ($stem->bunch_emerged_on !== null) {
                $entries->push($make($stem, 'bunch', $stem->bunch_emerged_on, $stem->hands
                    ? __('messages.stem_history_bunch_hands', ['stem' => $name, 'hands' => $stem->hands])
                    : __('messages.stem_history_bunch', ['stem' => $name])));
            }
            if ($stem->removed_on !== null && $stem->removal_reason !== null) {
                $entries->push($make($stem, 'removed', $stem->removed_on, $stem->removal_reason === StemRemovalReason::Harvested
                    ? ($stem->bunch_weight_kg !== null
                        ? __('messages.stem_history_harvested_kg', ['stem' => $name, 'kg' => (float) $stem->bunch_weight_kg])
                        : __('messages.stem_history_harvested', ['stem' => $name]))
                    : __('messages.stem_history_removed', ['stem' => $name, 'reason' => $stem->removal_reason->getLabel()])));
            }
        }

        Desuckering::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('plant_id', $plant->id)->with('creator')->get()
            ->each(fn (Desuckering $d) => $entries->push([
                'id' => 'desucker-'.$d->id,
                'type' => 'stem',
                'date' => $d->done_on->toDateString(),
                'at' => $d->created_at?->toIso8601String() ?? '',
                'by' => $d->creator?->name,
                'text' => $d->removed_count !== null
                    ? __('messages.desucker_history_count', ['count' => $d->removed_count])
                    : __('messages.desucker_history'),
                'body' => $d->notes,
            ]));

        return $entries;
    }

    /** @return array<string, mixed> */
    private function entry(string $type, ?CarbonInterface $at, Activity $activity, array $data): array
    {
        return [
            'id' => $type.'-'.$activity->id,
            'type' => $type,
            'date' => $at?->toDateString() ?? '',
            'at' => $at?->toIso8601String() ?? '',
            'by' => $activity->causer instanceof User ? $activity->causer->name : null,
            ...$data,
        ];
    }

    private function format(string $field, mixed $value, Collection $units, Collection $crops, Plant $plant): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return match ($field) {
            'status' => (PlantStatus::tryFrom((string) $value)?->getLabel()) ?? (string) $value,
            'land_unit_id' => $units[$value] ?? null,
            'crop_id' => $crops[$value]['name'] ?? null,
            'crop_variety_id' => $this->variety($crops, $plant->crop_id, $value),
            'rootstock_id' => collect($crops[$plant->crop_id]['rootstocks'] ?? [])->firstWhere('id', $value)['name'] ?? null,
            'location' => null,
            'planted_at' => substr((string) $value, 0, 10),
            'height_cm', 'canopy_diameter_cm', 'trunk_circumference_cm' => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.'),
            default => is_scalar($value) ? (string) $value : null,
        };
    }

    private function variety(Collection $crops, ?string $cropId, ?string $varietyId): ?string
    {
        if (! $varietyId) {
            return null;
        }
        foreach ($cropId ? [$crops[$cropId] ?? null] : $crops->all() as $crop) {
            $found = collect($crop['varieties'] ?? [])->firstWhere('id', $varietyId);
            if ($found) {
                return $found['name'];
            }
        }

        return null;
    }

    /** @return list<string> the unit and every unit above it */
    private function ancestors(?string $unitId): array
    {
        if (! $unitId) {
            return [];
        }
        $rows = DB::select(<<<'SQL'
            WITH RECURSIVE up AS (
                SELECT id, parent_id FROM land_units WHERE id = ?
                UNION ALL SELECT u.id, u.parent_id FROM land_units u JOIN up ON u.id = up.parent_id
            ) SELECT id FROM up
            SQL, [$unitId]);

        return array_column($rows, 'id');
    }
}

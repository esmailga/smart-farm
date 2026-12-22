<?php

namespace App\Domains\Blueprints\Services;

use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Blueprints\Lines\BlueprintLines;
use App\Domains\Blueprints\Models\ClientRecord;
use App\Domains\Catalogue\Models\GrowthStage;
use App\Domains\Fertilization\Models\FertilizationPlanAmount;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Activity;

/** What a client's crop, calendar or plan says, next to the blueprint it came from. */
class ClientRecords
{
    /**
     * States: same | changed (the client has its own version) | added (by the client) | removed (by the client) |
     * waiting (the blueprint changed and the client has not decided) | own (no blueprint).
     *
     * @return list<array{line: string, blueprint: string|null, client: string|null, state: string}>
     */
    public function compare(ClientRecord $record): array
    {
        $subject = $record->subject();
        if ($subject === null) {
            return [];
        }
        $lines = $record->kind->lines();
        $client = $lines->client($subject);
        $link = $record->link();
        $source = $link?->source();
        $blueprint = $source ? $lines->blueprint($source) : [];

        $rows = [];
        foreach (array_keys($blueprint + $client) as $key) {
            $theirs = $client[$key] ?? null;
            $ours = $blueprint[$key] ?? null;
            if (BlueprintLines::normal($theirs) === null && BlueprintLines::normal($ours) === null) {
                continue;
            }
            $rows[] = [
                'line' => $lines->label($key, $theirs ?? $ours),
                'blueprint' => $lines->text($key, $ours),
                'client' => $lines->text($key, $theirs),
                'state' => match (true) {
                    $source === null => 'own',
                    $lines->same($key, $ours, $theirs, $link) => 'same',
                    BlueprintLines::normal($link->base[$key] ?? null) !== BlueprintLines::normal($ours) => 'waiting',
                    BlueprintLines::normal($theirs) === null => 'removed',
                    BlueprintLines::normal($ours) === null => 'added',
                    default => 'changed',
                },
            ];
        }

        // A client's own crop has its own growth stages; the platform's stages are shared by everyone.
        if ($record->kind === BlueprintKind::Crop && $source === null) {
            foreach (GrowthStage::query()->withoutGlobalScopes()->where('crop_id', $record->id)->orderBy('sort')->get() as $stage) {
                $rows[] = ['line' => __('fields.growth_stage'), 'blueprint' => null, 'client' => "{$stage->bbch_code} · {$stage->name}", 'state' => 'own'];
            }
        }

        return $rows;
    }

    /** Lines that are not what the blueprint says; null for a record without a blueprint. */
    public function differences(ClientRecord $record): ?int
    {
        return $record->source_id === null ? null
            : count(array_filter($this->compare($record), fn (array $row) => ! in_array($row['state'], ['same', 'own'], true)));
    }

    /** Who changed the record or its lines, newest first. @return Collection<int, Activity> */
    public function history(ClientRecord $record, int $limit = 20): Collection
    {
        $parent = match ($record->kind) {
            BlueprintKind::Calendar => 'crop_calendar_id',
            BlueprintKind::Fertilization => 'fertilization_plan_id',
            BlueprintKind::Irrigation => 'irrigation_plan_id',
            default => null,
        };
        $lineIds = $parent === null ? [] : match ($record->kind) {
            BlueprintKind::Calendar => $record->subject()?->stages()->pluck('id')->all(),
            default => $record->subject()?->lines()->pluck('id')->all(),
        } ?? [];

        if ($record->kind === BlueprintKind::Fertilization) {
            $lineIds = [...$lineIds, ...FertilizationPlanAmount::query()->whereIn('fertilization_plan_line_id', $lineIds)->pluck('id')->all()];
        }

        return Activity::query()->with('causer')->where('organization_id', $record->organization_id)
            ->where(fn ($q) => $q->whereIn('subject_id', [$record->id, ...$lineIds])
                ->when($parent, fn ($q) => $q->orWhere("properties->old->{$parent}", $record->id)))
            ->latest()->latest('id')->limit($limit)->get();
    }
}

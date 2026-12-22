<?php

namespace App\Domains\Blueprints\Lines;

use App\Domains\Blueprints\Models\BlueprintLink;
use App\Domains\Calendar\Enums\CalendarMode;
use App\Domains\Calendar\Enums\CalendarReference;
use App\Domains\Calendar\Models\CropCalendar;
use App\Domains\Calendar\Models\CropCalendarStage;
use Illuminate\Database\Eloquent\Model;

/**
 * Crop calendars: how days or months are counted, the notes, and one line per growth stage.
 * Days and months cannot be mixed in one calendar, so when the counting differs the stages
 * and the counting are decided together.
 */
class CalendarLines extends BlueprintLines
{
    private const WHOLE = 'calendar';

    public function blueprint(Model $source): array
    {
        /** @var CropCalendar $source */
        $values = [
            'counting' => ['mode' => $source->mode->value, 'reference' => $source->reference?->value],
            'notes' => $source->notes,
        ];
        foreach ($source->stages()->get() as $stage) {
            $values['stage:'.$stage->growth_stage_id] = ['starts_at' => $stage->starts_at, 'ends_at' => $stage->ends_at, 'mode' => $source->mode->value];
        }

        return $values;
    }

    public function client(Model $subject): array
    {
        return $this->blueprint($subject);
    }

    public function groups(array $base, array $now, array $client): array
    {
        $groups = parent::groups($base, $now, $client);
        $counting = self::normal($now['counting']);
        if ($counting === self::normal($base['counting'] ?? null) && $counting === self::normal($client['counting'] ?? null)) {
            return $groups;
        }
        $whole = array_values(array_filter(array_keys($now + $base + $client), fn (string $key) => $key !== 'notes'));

        return [self::WHOLE => $whole, 'notes' => ['notes']];
    }

    public function groupLabel(string $group, array $keys, array $values): string
    {
        return $group === self::WHOLE ? __('blueprints.whole_calendar') : parent::groupLabel($group, $keys, $values);
    }

    public function apply(Model $subject, BlueprintLink $link, array $values, array $sections = []): void
    {
        /** @var CropCalendar $subject */
        if (isset($values['counting'])) {
            $subject->fill(['mode' => $values['counting']['mode'], 'reference' => $values['counting']['reference'] ?? null]);
        }
        if (array_key_exists('notes', $values)) {
            $subject->notes = $values['notes'];
        }
        foreach ($values as $key => $value) {
            if (! str_starts_with($key, 'stage:')) {
                continue;
            }
            $stageId = substr($key, 6);
            if ($value === null) {
                $subject->stages()->where('growth_stage_id', $stageId)->delete();

                continue;
            }
            $subject->stages()->updateOrCreate(['growth_stage_id' => $stageId], ['starts_at' => $value['starts_at'], 'ends_at' => $value['ends_at']]);
        }
        $this->order($subject, $link);
        $subject->touch();
    }

    public function label(string $key, mixed $value): string
    {
        return match (true) {
            $key === 'counting' => __('fields.calendar_mode'),
            $key === 'notes' => __('fields.notes'),
            default => (string) $this->stage(substr($key, 6)),
        };
    }

    public function text(string $key, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($key === 'notes') {
            return (string) $value;
        }
        if ($key === 'counting') {
            $mode = CalendarMode::from($value['mode']);

            return isset($value['reference']) ? $mode->getLabel().' · '.CalendarReference::from($value['reference'])->getLabel() : $mode->getLabel();
        }

        return __($value['mode'] === CalendarMode::Months->value ? 'blueprints.months' : 'blueprints.days', ['from' => $value['starts_at'], 'to' => $value['ends_at']]);
    }

    /** Keeps stages in the blueprint's order; the client's own ones stay where their dates put them. */
    private function order(CropCalendar $calendar, BlueprintLink $link): void
    {
        $order = $this->find(CropCalendar::class, $link->source_id)?->stages()->pluck('sort', 'growth_stage_id') ?? collect();
        $calendar->stages()->get()
            ->sortBy(fn (CropCalendarStage $stage) => [$order[$stage->growth_stage_id] ?? PHP_INT_MAX, $stage->starts_at])
            ->values()->each(fn (CropCalendarStage $stage, int $i) => $stage->update(['sort' => $i]));
    }
}

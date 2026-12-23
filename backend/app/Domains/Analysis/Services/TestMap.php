<?php

namespace App\Domains\Analysis\Services;

use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Enums\Level;
use App\Domains\Analysis\Enums\Measurement;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Models\LabTestResult;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Filament\Concerns\CalendarSchema;
use App\Filament\Org\Resources\LabTestResource;

/**
 * The map's soil and leaf test layer: for each measurement, the latest number of every area.
 * An area without its own number takes the one of the closest area above it, or of the whole
 * farm. Low and high come only from the platform's ranges.
 */
class TestMap
{
    /** Told apart without red and green alone: the panel and the map labels also show the numbers. */
    private const COLORS = ['low' => '#f59e0b', 'suitable' => '#16a34a', 'high' => '#dc2626', 'unknown' => '#2563eb', 'none' => '#a8a29e'];

    /**
     * @param  bool  $links  whether each number links to its test in the organization panel
     * @return array{measurements: list<array<string, mixed>>, levels: list<array{value: string, label: string, color: string}>}
     */
    public function layer(Farm $farm, bool $links): array
    {
        $units = LandUnit::query()->where('farm_id', $farm->id)->orderBy('sort')->orderBy('name')->get(['id', 'parent_id', 'name']);
        $parents = $units->pluck('parent_id', 'id')->all();
        $tests = LabTest::query()->where('farm_id', $farm->id)->whereIn('kind', [AnalysisKind::Soil, AnalysisKind::Leaf])->whereNotNull('sampled_on')
            ->with('results')
            // The newest; of samples from the same day, the one nearest the surface.
            ->orderByDesc('sampled_on')->orderByRaw('depth_from_cm ASC NULLS FIRST')->orderByDesc('created_at')->get();

        $latest = [];
        foreach ($tests as $test) {
            foreach ($test->results as $result) {
                $latest["{$test->kind->value}.{$result->measurement->value}"][$test->land_unit_id ?? ''] ??= [$test, $result];
            }
        }

        $measurements = [];
        foreach ([AnalysisKind::Soil, AnalysisKind::Leaf] as $kind) {
            foreach (Measurement::for($kind) as $measurement) {
                $found = $latest["{$kind->value}.{$measurement->value}"] ?? [];
                if ($found === []) {
                    continue;
                }
                $readings = array_map(fn (array $pair) => $this->reading($pair[0], $pair[1], $links), $found);
                $areas = [];
                foreach ($units as $unit) {
                    $source = $this->source($unit->id, $parents, $readings);
                    if ($source !== null) {
                        $areas[] = ['id' => $unit->id, 'name' => $unit->name, 'own' => $source === $unit->id, ...$readings[$source]];
                    }
                }
                $measurements[] = [
                    'key' => "{$kind->value}.{$measurement->value}",
                    'label' => $measurement->getLabel(),
                    'kind' => $kind->value,
                    'kind_label' => $kind->getLabel(),
                    'unit' => $measurement->unit($kind),
                    'farm' => $readings[''] ?? null,
                    'areas' => $areas,
                ];
            }
        }

        return ['measurements' => $measurements, 'levels' => array_map(fn (string $level, string $color) => ['value' => $level, 'color' => $color,
            'label' => Level::tryFrom($level)?->getLabel() ?? __("web.map.tests.{$level}")], array_keys(self::COLORS), self::COLORS)];
    }

    /** @return array<string, mixed> */
    private function reading(LabTest $test, LabTestResult $result, bool $links): array
    {
        $level = app(MeasurementRanges::class)->forResult($test, $result)?->levelOf((float) $result->value)->value ?? 'unknown';

        return [
            'value' => (float) $result->value,
            'level' => $level,
            'color' => self::COLORS[$level],
            'method' => $result->method?->getLabel(),
            'depth' => $test->depth_to_cm === null ? null : __('fields.depth_range', ['from' => $test->depth_from_cm ?? 0, 'to' => $test->depth_to_cm]),
            'crop' => $test->kind === AnalysisKind::Leaf ? (CalendarSchema::crops()[$test->crop_id] ?? null) : null,
            'date' => $test->sampled_on?->toDateString(),
            'url' => $links ? LabTestResource::getUrl('view', ['record' => $test->id, 'tenant' => tenant()], panel: 'org') : null,
        ];
    }

    /**
     * The area whose number applies: itself, the closest one above it, or '' for the whole farm.
     *
     * @param  array<string, string|null>  $parents
     * @param  array<string, array<string, mixed>>  $readings
     */
    private function source(string $id, array $parents, array $readings): ?string
    {
        for ($at = $id, $steps = 0; $at !== null && $steps < 20; $at = $parents[$at] ?? null, $steps++) {
            if (isset($readings[$at])) {
                return $at;
            }
        }

        return isset($readings['']) ? '' : null;
    }
}

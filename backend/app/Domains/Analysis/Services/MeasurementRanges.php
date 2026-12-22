<?php

namespace App\Domains\Analysis\Services;

use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Enums\LabMethod;
use App\Domains\Analysis\Enums\Measurement;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Models\LabTestResult;
use App\Domains\Analysis\Models\MeasurementRange;
use Illuminate\Database\Eloquent\Collection;

/** Finds the platform's range that applies to a result. */
class MeasurementRanges
{
    /** @var array<string, Collection<int, MeasurementRange>> ranges by kind, loaded once per request */
    private array $loaded = [];

    public function forResult(LabTest $test, LabTestResult $result): ?MeasurementRange
    {
        return $this->find($test->kind, $result->measurement, $test->crop_id, $result->method);
    }

    /**
     * The closest match: a range for the lab method wins over one for any method (numbers from
     * different methods can't be compared), then a range for the crop over one for every crop.
     * A range for one method is never used for a result whose method differs or is not known.
     */
    public function find(AnalysisKind $kind, Measurement $measurement, ?string $cropId, ?LabMethod $method): ?MeasurementRange
    {
        $this->loaded[$kind->value] ??= MeasurementRange::query()->where('kind', $kind)->get();

        return $this->loaded[$kind->value]
            ->filter(fn (MeasurementRange $r) => $r->measurement === $measurement
                && ($r->method === null || $r->method === $method)
                && ($r->crop_id === null || $r->crop_id === $cropId))
            ->sortByDesc(fn (MeasurementRange $r) => ($r->method !== null ? 2 : 0) + ($r->crop_id !== null ? 1 : 0))
            ->first();
    }
}

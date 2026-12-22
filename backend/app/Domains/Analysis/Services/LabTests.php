<?php

namespace App\Domains\Analysis\Services;

use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Enums\FieldCheck;
use App\Domains\Analysis\Enums\LabMethod;
use App\Domains\Analysis\Enums\Level;
use App\Domains\Analysis\Enums\Measurement;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Models\LabTestResult;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Irrigation\Models\IrrigationAsset;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Records soil, water and leaf tests, their results and review. */
class LabTests
{
    /** Spots kept on the map for one sample. */
    public const MAX_POINTS = 60;

    /** What describes the sample. Everything else is results or the review. */
    private const SAMPLE = ['land_unit_id', 'irrigation_asset_id', 'crop_id', 'sampled_on', 'depth_from_cm', 'depth_to_cm', 'spots', 'lab_name', 'texture', 'field_check', 'notes', 'points'];

    public function __construct(private readonly MeasurementRanges $ranges) {}

    /**
     * @param  array<string, mixed>  $data  the sample's fields
     * @param  array<string, array{value?: mixed, method?: mixed}>|null  $results  by measurement; null leaves them alone
     */
    public function create(Farm $farm, User $user, AnalysisKind $kind, array $data, ?array $results = null): LabTest
    {
        return DB::transaction(function () use ($farm, $user, $kind, $data, $results): LabTest {
            $test = new LabTest(['organization_id' => $farm->organization_id, 'farm_id' => $farm->id, 'kind' => $kind,
                'sampled_by' => $user->id, 'created_by' => $user->id]);
            $test->fill($this->sample($farm, $kind, $data))->save();
            if ($results !== null && $this->saveResults($test, $results)) {
                app(SampleRequests::class)->resultsArrived($test, $user);
            }

            return $test;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, array{value?: mixed, method?: mixed}>|null  $results
     */
    public function update(LabTest $test, array $data, ?array $results = null, ?User $user = null): LabTest
    {
        return DB::transaction(function () use ($test, $data, $results, $user): LabTest {
            $farm = Farm::query()->withoutGlobalScopes()->findOrFail($test->farm_id);
            $waiting = $test->sampled_on === null;
            $hadResults = $test->results()->exists();
            $test->fill($this->sample($farm, $test->kind, $data));
            $taken = $waiting && $test->sampled_on !== null;
            if ($taken) {
                $test->sampled_by = $user?->id;
            }
            // The advice was written for this sample and these numbers: say so when they change.
            $changed = $test->isDirty(['land_unit_id', 'irrigation_asset_id', 'crop_id', 'depth_from_cm', 'depth_to_cm', 'texture', 'field_check']);
            if ($results !== null) {
                $changed = $this->saveResults($test, $results) || $changed;
            }
            if ($changed && $test->reviewed_at !== null) {
                $test->changed_after_review_at = now();
                app(AmountSuggestions::class)->clear($test); // they came from the old numbers
            }
            $test->save();
            $arrived = ! $hadResults && $test->results()->exists();
            if ($taken) {
                // With the numbers already in, one message about the results is enough.
                app(SampleRequests::class)->taken($test, $user, tell: ! $arrived);
            }
            if ($arrived) {
                app(SampleRequests::class)->resultsArrived($test, $user);
            }

            return $test;
        });
    }

    public function review(LabTest $test, User $user, string $advice): void
    {
        if (! $test->results()->exists()) {
            throw ValidationException::withMessages(['advice' => __('messages.lab_test_no_results')]);
        }
        DB::transaction(function () use ($test, $user, $advice): void {
            $test->update(['advice' => $advice, 'reviewed_by' => $user->id, 'reviewed_at' => now(), 'changed_after_review_at' => null]);
            app(AmountSuggestions::class)->refresh($test);
            app(SampleRequests::class)->reviewed($test, $user);
        });
    }

    /**
     * The numbers to show, in the usual order: each with its unit, its level when the platform
     * has set a range, and the number before it from the same place.
     *
     * @return list<array{measurement: Measurement, method: LabMethod|null, value: float, unit: string|null, level: Level|null,
     *     low_below: float|null, high_above: float|null, previous: array{value: float, date: string}|null}>
     */
    public function readings(LabTest $test): array
    {
        $earlier = $this->earlier($test);
        $rows = [];
        foreach (Measurement::for($test->kind) as $measurement) {
            /** @var LabTestResult|null $result */
            $result = $test->results->firstWhere('measurement', $measurement);
            if ($result === null) {
                continue;
            }
            $range = $this->ranges->forResult($test, $result);
            $rows[] = [
                'measurement' => $measurement,
                'method' => $result->method,
                'value' => (float) $result->value,
                'unit' => $measurement->unit($test->kind),
                'level' => $range?->levelOf((float) $result->value),
                'low_below' => $range?->low_below !== null ? (float) $range->low_below : null,
                'high_above' => $range?->high_above !== null ? (float) $range->high_above : null,
                'previous' => $earlier[$measurement->value.'|'.$result->method?->value] ?? null,
            ];
        }

        return $rows;
    }

    /**
     * The latest earlier number of each measurement, by "measurement|method", from the same
     * place and depth: numbers from another method or depth say nothing about change.
     *
     * @return array<string, array{value: float, date: string}>
     */
    private function earlier(LabTest $test): array
    {
        if ($test->sampled_on === null) {
            return [];
        }
        $latest = [];
        $this->samePlace($test)->whereKeyNot($test->id)
            ->whereDate('sampled_on', '<', $test->sampled_on)
            ->with('results')->orderByDesc('sampled_on')->orderByDesc('created_at')->limit(20)->get()
            ->each(function (LabTest $old) use (&$latest): void {
                foreach ($old->results as $r) {
                    $latest[$r->measurement->value.'|'.$r->method?->value] ??= ['value' => (float) $r->value, 'date' => $old->sampled_on->toDateString()];
                }
            });

        return $latest;
    }

    /**
     * Every number over time, oldest first, for measurements with at least two that can be
     * compared: same place, depth and method.
     *
     * @return array<string, array{measurement: Measurement, low_below: float|null, high_above: float|null, points: list<array{date: string, value: float}>}>
     */
    public function history(LabTest $test): array
    {
        if ($test->sampled_on === null) {
            return [];
        }
        $tests = $this->samePlace($test)->whereNotNull('sampled_on')->with('results')->orderBy('sampled_on')->orderBy('created_at')->get();
        $history = [];
        foreach (Measurement::for($test->kind) as $measurement) {
            /** @var LabTestResult|null $own */
            $own = $test->results->firstWhere('measurement', $measurement);
            if ($own === null) {
                continue;
            }
            $points = [];
            foreach ($tests as $one) {
                $result = $one->results->first(fn (LabTestResult $r) => $r->measurement === $measurement && $r->method === $own->method);
                if ($result !== null) {
                    $points[] = ['date' => (string) $one->sampled_on?->toDateString(), 'value' => (float) $result->value];
                }
            }
            if (count($points) < 2) {
                continue;
            }
            $range = $this->ranges->forResult($test, $own);
            $history[$measurement->value] = [
                'measurement' => $measurement,
                'low_below' => $range?->low_below !== null ? (float) $range->low_below : null,
                'high_above' => $range?->high_above !== null ? (float) $range->high_above : null,
                'points' => $points,
            ];
        }

        return $history;
    }

    /** @return Builder<LabTest> tests of the same place and depth, this one included */
    private function samePlace(LabTest $test): Builder
    {
        return LabTest::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->where('farm_id', $test->farm_id)->where('kind', $test->kind)
            ->where('land_unit_id', $test->land_unit_id)->where('irrigation_asset_id', $test->irrigation_asset_id)
            ->where('depth_from_cm', $test->depth_from_cm)->where('depth_to_cm', $test->depth_to_cm)
            ->when($test->kind === AnalysisKind::Leaf, fn ($q) => $q->where('crop_id', $test->crop_id));
    }

    /**
     * Keeps only what fits this kind of test and checks that the place is on the farm.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function sample(Farm $farm, AnalysisKind $kind, array $data): array
    {
        $sample = array_intersect_key($data, array_flip(self::SAMPLE));
        $sample = array_map(fn (mixed $v) => $v === '' ? null : $v, $sample);

        if ($kind === AnalysisKind::Water) {
            $sample = [...$sample, 'land_unit_id' => null, 'crop_id' => null];
        } else {
            $sample['irrigation_asset_id'] = null;
        }
        if ($kind !== AnalysisKind::Soil) {
            $sample = [...$sample, 'depth_from_cm' => null, 'depth_to_cm' => null, 'texture' => null, 'field_check' => null];
        } elseif (array_key_exists('field_check', $sample)) {
            $sample['field_check'] = $this->fieldCheck((array) $sample['field_check']);
        }

        if (array_key_exists('points', $sample)) {
            $sample['points'] = $this->points((array) $sample['points']);
        }

        $errors = [];
        if (isset($sample['land_unit_id']) && ! LandUnit::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('farm_id', $farm->id)->whereKey($sample['land_unit_id'])->exists()) {
            $errors['land_unit_id'] = __('messages.lab_test_place_not_on_farm');
        }
        if (isset($sample['irrigation_asset_id']) && ! IrrigationAsset::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('farm_id', $farm->id)->whereKey($sample['irrigation_asset_id'])->exists()) {
            $errors['irrigation_asset_id'] = __('messages.watering_source_not_on_farm');
        }
        if (isset($sample['sampled_on']) && CarbonImmutable::parse($sample['sampled_on'])->toDateString() > CarbonImmutable::now($farm->timezone)->toDateString()) {
            $errors['sampled_on'] = __('messages.lab_test_date_in_future');
        }
        if (isset($sample['depth_from_cm'], $sample['depth_to_cm']) && (int) $sample['depth_to_cm'] <= (int) $sample['depth_from_cm']) {
            $errors['depth_to_cm'] = __('messages.lab_test_depth_order');
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $sample;
    }

    /**
     * @param  array<int, mixed>  $points
     * @return list<array{lng: float, lat: float}>|null
     */
    private function points(array $points): ?array
    {
        $kept = [];
        foreach (array_slice($points, 0, self::MAX_POINTS) as $point) {
            if (is_array($point) && is_numeric($point['lng'] ?? null) && is_numeric($point['lat'] ?? null)) {
                $kept[] = ['lng' => round((float) $point['lng'], 7), 'lat' => round((float) $point['lat'], 7)];
            }
        }

        return $kept === [] ? null : $kept;
    }

    /**
     * @param  array<string, mixed>  $answers
     * @return array<string, string>|null
     */
    private function fieldCheck(array $answers): ?array
    {
        $kept = [];
        foreach (FieldCheck::cases() as $check) {
            $answer = $answers[$check->value] ?? null;
            if (is_string($answer) && in_array($answer, $check->answers(), true)) {
                $kept[$check->value] = $answer;
            }
        }

        return $kept === [] ? null : $kept;
    }

    /**
     * Saves the numbers given and removes the ones left empty.
     *
     * @param  array<string, array{value?: mixed, method?: mixed}>  $results
     * @return bool whether any number or method changed
     */
    private function saveResults(LabTest $test, array $results): bool
    {
        $changed = false;
        $current = $test->results()->get()->keyBy(fn (LabTestResult $r) => $r->measurement->value);
        foreach (Measurement::for($test->kind) as $measurement) {
            $value = $results[$measurement->value]['value'] ?? null;
            $existing = $current->get($measurement->value);
            if ($value === null || $value === '') {
                $changed = $existing?->delete() || $changed;

                continue;
            }
            if (! is_numeric($value) || (float) $value < 0 || (float) $value > $measurement->max($test->kind)) {
                throw ValidationException::withMessages([$measurement->value => __('messages.lab_test_bad_number', [
                    'measurement' => $measurement->getLabel(), 'max' => $measurement->max($test->kind),
                ])]);
            }
            $method = $results[$measurement->value]['method'] ?? null;
            $method = $method instanceof LabMethod ? $method : LabMethod::tryFrom((string) $method);
            $result = $existing ?? $test->results()->make(['measurement' => $measurement]);
            $result->fill(['value' => $value, 'method' => in_array($method, $measurement->methods($test->kind), true) ? $method : null]);
            if (! $result->exists || $result->isDirty(['value', 'method'])) {
                $result->save();
                $changed = true;
            }
        }
        $test->unsetRelation('results');

        return $changed;
    }
}

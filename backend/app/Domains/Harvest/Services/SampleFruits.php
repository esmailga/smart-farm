<?php

namespace App\Domains\Harvest\Services;

use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Services\TagCodeGenerator;
use App\Domains\Harvest\Enums\FruitStatus;
use App\Domains\Harvest\Models\Fruit;
use App\Domains\Harvest\Models\FruitMeasurement;
use App\Support\Uploads\ImageUploads;
use App\Support\Uploads\ImageUse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Tags single fruits on a sample plant and records their measurements over time.
 * Fruit tag codes look like plant tags but start with "F", and are unique in the
 * organization, so the same QR scanner route opens either.
 */
class SampleFruits
{
    /** Most fruits tagged in one go. */
    public const MAX_BATCH = 50;

    public function __construct(private readonly ImageUploads $images) {}

    /**
     * @param  array{count?: int|null, position?: string|null, set_on?: string|null, notes?: string|null}  $data
     * @return list<Fruit>
     */
    public function tag(Farm $farm, Plant $plant, array $data): array
    {
        abort_unless($plant->farm_id === $farm->id, 404);
        if (! FruitCounter::countable($plant->crop_id)) {
            throw ValidationException::withMessages(['plant' => __('messages.fruit_leaf_crop')]);
        }
        $count = max(1, min(self::MAX_BATCH, (int) ($data['count'] ?? 1)));

        return DB::transaction(function () use ($farm, $plant, $data, $count): array {
            $fruits = [];
            foreach ($this->codes($farm->organization_id, $count) as $code) {
                $fruits[] = Fruit::query()->create([
                    'farm_id' => $farm->id,
                    'plant_id' => $plant->id,
                    'tag_code' => $code,
                    'position' => $data['position'] ?? null,
                    'set_on' => $data['set_on'] ?? null,
                    'notes' => $data['notes'] ?? null,
                    'created_by' => auth()->id(),
                ]);
            }

            return $fruits;
        });
    }

    /**
     * @param  array{measured_on: string, diameter_mm?: float|null, length_mm?: float|null, weight_g?: float|null,
     *     colour?: string|null, brix?: float|null, defects?: string|null, notes?: string|null}  $data
     */
    public function measure(Fruit $fruit, array $data, ?UploadedFile $photo = null): FruitMeasurement
    {
        $values = array_filter(array_intersect_key($data, array_flip(['diameter_mm', 'length_mm', 'weight_g', 'colour', 'brix', 'defects'])),
            fn ($v) => $v !== null && $v !== '');
        if ($values === [] && $photo === null) {
            throw ValidationException::withMessages(['measurement' => __('messages.fruit_measurement_empty')]);
        }

        $image = $photo === null ? null : $this->images->storeOne(
            $photo, "fruit-photos/{$fruit->organization_id}/{$fruit->id}", ImageUse::FruitPhoto, auth()->user(), 'photo',
            Farm::query()->withoutGlobalScopes()->findOrFail($fruit->farm_id),
        );

        try {
            return FruitMeasurement::query()->create([
                'fruit_id' => $fruit->id,
                'measured_on' => Carbon::parse($data['measured_on'])->toDateString(),
                ...$values,
                'photo_path' => $image?->path,
                'photo_size' => $image?->size,
                'notes' => $data['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);
        } catch (\Throwable $e) {
            $image?->delete();
            throw $e;
        }
    }

    /** Marks a fruit picked, dropped, damaged or removed (or growing again). */
    public function setStatus(Fruit $fruit, FruitStatus $status, ?string $on): Fruit
    {
        $fruit->update([
            'status' => $status,
            'status_on' => $status === FruitStatus::Growing ? null : ($on ?? Farm::query()->withoutGlobalScopes()->findOrFail($fruit->farm_id)->today()->toDateString()),
        ]);

        return $fruit;
    }

    /**
     * Average weight (g) of the sample fruits of a crop on the farm, from each fruit's
     * latest weighing, when at least one was weighed.
     */
    public function averageWeight(Farm $farm, string $cropId, ?string $varietyId = null): ?float
    {
        $avg = DB::table('fruit_measurements as m')
            ->join('fruits as f', 'f.id', '=', 'm.fruit_id')
            ->join('plants as p', 'p.id', '=', 'f.plant_id')
            ->where('f.farm_id', $farm->id)->whereNull('f.deleted_at')->where('p.crop_id', $cropId)
            ->when($varietyId, fn ($q) => $q->where('p.crop_variety_id', $varietyId))
            ->whereNotNull('m.weight_g')
            ->whereRaw('m.measured_on = (SELECT MAX(m2.measured_on) FROM fruit_measurements m2 WHERE m2.fruit_id = m.fruit_id AND m2.weight_g IS NOT NULL)')
            ->avg('m.weight_g');

        return $avg === null ? null : round((float) $avg, 2);
    }

    /** @return list<string> */
    private function codes(string $organizationId, int $count): array
    {
        $codes = [];
        $alphabet = TagCodeGenerator::ALPHABET;
        $max = strlen($alphabet) - 1;
        $random = function (int $length) use ($alphabet, $max): string {
            $out = '';
            for ($i = 0; $i < $length; $i++) {
                $out .= $alphabet[random_int(0, $max)];
            }

            return $out;
        };
        while (count($codes) < $count) {
            $batch = [];
            for ($i = count($codes); $i < $count; $i++) {
                $batch['F'.$random(3).'-'.$random(4)] = true;
            }
            $batch = array_diff_key($batch, array_flip($codes));
            $taken = Fruit::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('organization_id', $organizationId)
                ->whereIn('tag_code', array_keys($batch))->pluck('tag_code')->all();
            $takenByPlants = Plant::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('organization_id', $organizationId)
                ->whereIn('tag_code', array_keys($batch))->pluck('tag_code')->all();
            $codes = [...$codes, ...array_keys(array_diff_key($batch, array_flip([...$taken, ...$takenByPlants])))];
        }

        return array_slice($codes, 0, $count);
    }
}

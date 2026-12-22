<?php

namespace App\Domains\Weather\Services;

use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use App\Domains\Weather\Models\FarmWeatherSetting;
use App\Domains\Weather\Support\CropWeatherDefaults;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The values in use for each crop on a farm: the crop's defaults with the farm's own changes on top. */
class FarmWeatherSettings
{
    public function __construct(private readonly CropCatalogue $catalogue) {}

    /**
     * Crops planted on the farm (root crop ids).
     *
     * @return Collection<int, string>
     */
    public function cropIds(Farm $farm): Collection
    {
        return DB::table('plants')->where('farm_id', $farm->id)->whereNull('deleted_at')->whereNotNull('crop_id')
            ->distinct()->pluck('crop_id')
            ->concat(DB::table('land_units')->where('farm_id', $farm->id)->whereNull('deleted_at')->whereNotNull('crop_id')->distinct()->pluck('crop_id'))
            ->unique()->values();
    }

    /**
     * Values per planted crop, with the defaults and whether the farm changed each one.
     *
     * @return Collection<string, array{crop_id: string, code: string|null, name: string, image_url: string|null, values: array<string, float>, defaults: array<string, float>, changed: list<string>}>
     */
    public function forFarm(Farm $farm): Collection
    {
        $crops = $this->catalogue->byId($farm->organization_id);
        $own = FarmWeatherSetting::query()->withoutGlobalScopes()->where('farm_id', $farm->id)->get()->keyBy(fn ($s) => $s->crop_id ?? '');

        return $this->cropIds($farm)->mapWithKeys(function (string $cropId) use ($crops, $own) {
            $crop = $crops->get($cropId);
            $defaults = CropWeatherDefaults::for($crop['code'] ?? null);
            $changes = array_intersect_key((array) ($own->get($cropId)?->values ?? []), $defaults);

            return [$cropId => [
                'crop_id' => $cropId,
                'code' => $crop['code'] ?? null,
                'name' => (string) ($crop['name'] ?? ''),
                'image_url' => $crop['image_url'] ?? null,
                'values' => array_map('floatval', [...$defaults, ...$changes]),
                'defaults' => $defaults,
                'changed' => array_keys($changes),
            ]];
        })->sortBy('name');
    }

    /**
     * Values for one crop (or the general defaults when the farm has no crops yet).
     *
     * @return array<string, float>
     */
    public function values(Farm $farm, ?string $cropId): array
    {
        return $this->forFarm($farm)->get((string) $cropId)['values'] ?? CropWeatherDefaults::for(null);
    }

    /**
     * Saves the farm's values for a crop. A value equal to the default (or left empty) goes back to the default.
     *
     * @param  array<string, mixed>  $input
     */
    public function save(Farm $farm, string $cropId, array $input): void
    {
        $crop = $this->catalogue->byId($farm->organization_id)->get($cropId)
            ?? throw ValidationException::withMessages(['crop_id' => __('validation.exists', ['attribute' => __('fields.crop')])]);
        $defaults = CropWeatherDefaults::for($crop['code']);

        $values = [];
        foreach (CropWeatherDefaults::KEYS as $key) {
            $value = $input[$key] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            [$min, $max] = CropWeatherDefaults::RANGES[$key];
            if (! is_numeric($value) || (float) $value < $min || (float) $value > $max) {
                throw ValidationException::withMessages([$key => __('validation.between.numeric', ['attribute' => __("web.weather.setting.{$key}"), 'min' => $min, 'max' => $max])]);
            }
            if (abs((float) $value - $defaults[$key]) > 1e-9) {
                $values[$key] = round((float) $value, 2);
            }
        }

        $setting = FarmWeatherSetting::query()->withoutGlobalScopes()->where('farm_id', $farm->id)->where('crop_id', $cropId)->first();
        if ($values === []) {
            $setting?->delete();

            return;
        }
        $setting ??= new FarmWeatherSetting(['organization_id' => $farm->organization_id, 'farm_id' => $farm->id, 'crop_id' => $cropId]);
        $setting->fill(['values' => $values])->save();
    }
}

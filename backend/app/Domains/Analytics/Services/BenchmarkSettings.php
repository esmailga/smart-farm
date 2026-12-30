<?php

namespace App\Domains\Analytics\Services;

use App\Domains\Billing\Models\PlatformSetting;

/**
 * Platform-wide rules defining which farms count as "in similar conditions" for
 * cross-organization Advanced Analytics benchmarks. Stored in platform_settings.
 */
class BenchmarkSettings
{
    public const KEY = 'analytics.similar_conditions';

    public const MISSING_SKIP = 'skip_criterion';

    public const MISSING_EXCLUDE = 'exclude_farm';

    /** @var array<string, mixed>|null */
    private ?array $cache = null;

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'enabled' => true,
            'min_farms' => 3,
            'exclude_same_organization' => false,
            'window_years' => 0,
            'missing_data_policy' => self::MISSING_SKIP,
            // Geography & scale
            'match_governorate' => false,
            'match_district' => false,
            'max_distance_km' => null,
            'elevation_tolerance_m' => null,
            'area_tolerance_pct' => null,
            // Agronomy & crop
            'match_crop' => true,
            'match_variety' => false,
            'match_irrigation_method' => false,
            // Climate & weather
            'rain_tolerance_pct' => null,
            'gdd_tolerance_pct' => null,
            'temp_tolerance_c' => null,
            // Soil
            'match_soil_texture' => false,
            'soil_ph_tolerance' => null,
            'soil_ec_tolerance' => null,
        ];
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        if ($this->cache === null) {
            $stored = PlatformSetting::query()->find(self::KEY)?->value;
            $this->cache = self::normalize(is_array($stored) ? $stored : []);
        }

        return $this->cache;
    }

    public function enabled(): bool
    {
        return (bool) $this->all()['enabled'];
    }

    public function minFarms(): int
    {
        return max(1, (int) $this->all()['min_farms']);
    }

    public function flush(): void
    {
        $this->cache = null;
    }

    /** @param array<string, mixed> $values */
    public function save(array $values): void
    {
        $normalized = self::normalize($values);
        PlatformSetting::query()->updateOrCreate(['key' => self::KEY], ['value' => $normalized]);
        $this->cache = $normalized;

        activity('analytics')->causedBy(auth()->user())->event('updated')
            ->withProperties(['attributes' => $normalized])
            ->log('benchmark_settings_updated');
    }

    /**
     * Human-readable list of active matching conditions in the current locale.
     *
     * @return list<string>
     */
    public function activeLabels(): array
    {
        $s = $this->all();
        $labels = [];

        if ($s['match_crop']) {
            $labels[] = __('benchmarks.criteria.same_crop');
        }
        if ($s['match_variety']) {
            $labels[] = __('benchmarks.criteria.same_variety');
        }
        if ($s['match_governorate']) {
            $labels[] = __('benchmarks.criteria.same_governorate');
        }
        if ($s['match_district']) {
            $labels[] = __('benchmarks.criteria.same_district');
        }
        if ($s['max_distance_km'] !== null) {
            $labels[] = __('benchmarks.criteria.max_distance', ['km' => $s['max_distance_km']]);
        }
        if ($s['elevation_tolerance_m'] !== null) {
            $labels[] = __('benchmarks.criteria.elevation', ['m' => $s['elevation_tolerance_m']]);
        }
        if ($s['area_tolerance_pct'] !== null) {
            $labels[] = __('benchmarks.criteria.area', ['pct' => $s['area_tolerance_pct']]);
        }
        if ($s['match_irrigation_method']) {
            $labels[] = __('benchmarks.criteria.irrigation_method');
        }
        if ($s['rain_tolerance_pct'] !== null) {
            $labels[] = __('benchmarks.criteria.rain', ['pct' => $s['rain_tolerance_pct']]);
        }
        if ($s['gdd_tolerance_pct'] !== null) {
            $labels[] = __('benchmarks.criteria.gdd', ['pct' => $s['gdd_tolerance_pct']]);
        }
        if ($s['temp_tolerance_c'] !== null) {
            $labels[] = __('benchmarks.criteria.temp', ['c' => $s['temp_tolerance_c']]);
        }
        if ($s['match_soil_texture']) {
            $labels[] = __('benchmarks.criteria.soil_texture');
        }
        if ($s['soil_ph_tolerance'] !== null) {
            $labels[] = __('benchmarks.criteria.soil_ph', ['ph' => $s['soil_ph_tolerance']]);
        }
        if ($s['soil_ec_tolerance'] !== null) {
            $labels[] = __('benchmarks.criteria.soil_ec', ['ec' => $s['soil_ec_tolerance']]);
        }

        return $labels;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function normalize(array $input): array
    {
        $d = self::defaults();
        $bool = fn (string $k) => (bool) ($input[$k] ?? $d[$k]);
        $posInt = fn (string $k, int $min, int $max): ?int => isset($input[$k]) && $input[$k] !== '' && $input[$k] !== null
            ? max($min, min($max, (int) $input[$k])) : null;
        $posFloat = fn (string $k, float $min, float $max): ?float => isset($input[$k]) && $input[$k] !== '' && $input[$k] !== null
            ? round(max($min, min($max, (float) $input[$k])), 2) : null;
        $policy = in_array($input['missing_data_policy'] ?? null, [self::MISSING_SKIP, self::MISSING_EXCLUDE], true)
            ? $input['missing_data_policy']
            : self::MISSING_SKIP;

        return [
            'enabled' => $bool('enabled'),
            'min_farms' => max(1, min(100, (int) ($input['min_farms'] ?? $d['min_farms']))),
            'exclude_same_organization' => $bool('exclude_same_organization'),
            'window_years' => max(0, min(5, (int) ($input['window_years'] ?? $d['window_years']))),
            'missing_data_policy' => $policy,
            'match_governorate' => $bool('match_governorate'),
            'match_district' => $bool('match_district'),
            'max_distance_km' => $posFloat('max_distance_km', 1, 5000),
            'elevation_tolerance_m' => $posInt('elevation_tolerance_m', 10, 5000),
            'area_tolerance_pct' => $posInt('area_tolerance_pct', 5, 500),
            'match_crop' => $bool('match_crop'),
            'match_variety' => $bool('match_variety'),
            'match_irrigation_method' => $bool('match_irrigation_method'),
            'rain_tolerance_pct' => $posInt('rain_tolerance_pct', 5, 500),
            'gdd_tolerance_pct' => $posInt('gdd_tolerance_pct', 5, 500),
            'temp_tolerance_c' => $posFloat('temp_tolerance_c', 0.5, 20),
            'match_soil_texture' => $bool('match_soil_texture'),
            'soil_ph_tolerance' => $posFloat('soil_ph_tolerance', 0.1, 5),
            'soil_ec_tolerance' => $posFloat('soil_ec_tolerance', 0.1, 20),
        ];
    }
}

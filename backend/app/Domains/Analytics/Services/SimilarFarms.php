<?php

namespace App\Domains\Analytics\Services;

use App\Domains\Farms\Models\Farm;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Finds other active farms across the platform that match the platform admin's
 * "similar conditions" rules (geography, elevation, size, crop, variety, irrigation
 * method, climate, and soil) for a given reference farm.
 */
class SimilarFarms
{
    /** @var array<string, string> crop_id => root crop_id */
    private array $rootCrops = [];

    /** @var array<string, string> variety_id => root variety_id */
    private array $rootVarieties = [];

    /** @var array<string, string> condition_id => root condition_id */
    private array $rootConditions = [];

    /** @var array<string, array<string, mixed>> farm_id => cached profile */
    private array $profiles = [];

    public function __construct(private readonly BenchmarkSettings $settings) {}

    public function flush(): void
    {
        $this->rootCrops = $this->rootVarieties = $this->rootConditions = $this->profiles = [];
    }

    /**
     * Resolve a crop id (global or organization override) to its root id so overrides
     * across organizations still compare as the same crop.
     */
    public function rootCropId(?string $cropId): ?string
    {
        if ($cropId === null || $cropId === '') {
            return null;
        }
        if ($this->rootCrops === []) {
            $rows = DB::table('crops')->get(['id', 'base_id']);
            foreach ($rows as $r) {
                $this->rootCrops[$r->id] = $r->base_id ?? $r->id;
            }
        }

        return $this->rootCrops[$cropId] ?? $cropId;
    }

    public function rootVarietyId(?string $varietyId): ?string
    {
        if ($varietyId === null || $varietyId === '') {
            return null;
        }
        if ($this->rootVarieties === []) {
            $rows = DB::table('crop_varieties')->get(['id', 'base_id']);
            foreach ($rows as $r) {
                $this->rootVarieties[$r->id] = $r->base_id ?? $r->id;
            }
        }

        return $this->rootVarieties[$varietyId] ?? $varietyId;
    }

    public function rootConditionId(?string $conditionId): ?string
    {
        if ($conditionId === null || $conditionId === '') {
            return null;
        }
        if ($this->rootConditions === []) {
            $rows = DB::table('health_conditions')->get(['id', 'base_id']);
            foreach ($rows as $r) {
                $this->rootConditions[$r->id] = $r->base_id ?? $r->id;
            }
        }

        return $this->rootConditions[$conditionId] ?? $conditionId;
    }

    /** Whether a season ending on $toDate falls within the configured year window. */
    public function yearMatches(string $toDate, ?int $targetYear): bool
    {
        if ($targetYear === null) {
            return true;
        }
        $year = (int) substr($toDate, 0, 4);
        $window = (int) $this->settings->all()['window_years'];

        return abs($year - $targetYear) <= $window;
    }

    /**
     * Active peer farms matching the admin-configured similar conditions.
     *
     * @return Collection<int, Farm>
     */
    public function matching(Farm $farm, ?string $cropId = null, ?int $year = null, bool $sameCurrency = false): Collection
    {
        $cfg = $this->settings->all();
        if (! $cfg['enabled']) {
            return collect();
        }

        $rootCrop = $this->rootCropId($cropId);
        $farmCurrency = DB::table('organizations')->where('id', $farm->organization_id)->value('currency');

        $query = Farm::query()->withoutGlobalScopes()
            ->join('organizations', 'organizations.id', '=', 'farms.organization_id')
            ->where('farms.id', '!=', $farm->id)
            ->where('farms.is_active', true)
            ->whereNull('farms.deleted_at')
            ->where('organizations.is_active', true)
            ->whereNull('organizations.deleted_at')
            ->select('farms.*');

        if ($cfg['exclude_same_organization']) {
            $query->where('farms.organization_id', '!=', $farm->organization_id);
        }

        if ($sameCurrency && $farmCurrency !== null) {
            $query->where('organizations.currency', $farmCurrency);
        }

        $candidates = $query->get();
        if ($candidates->isEmpty()) {
            return collect();
        }

        $targetProfile = $this->profile($farm, $year);
        $distances = $cfg['max_distance_km'] !== null ? $this->distancesKm($farm, $candidates->pluck('id')->all()) : [];

        return $candidates->filter(function (Farm $peer) use ($farm, $cfg, $rootCrop, $year, $targetProfile, $distances): bool {
            $excludeMissing = $cfg['missing_data_policy'] === BenchmarkSettings::MISSING_EXCLUDE;

            // 1. Governorate
            if ($cfg['match_governorate']) {
                $a = self::normText($farm->governorate);
                $b = self::normText($peer->governorate);
                if ($a === null || $b === null) {
                    if ($excludeMissing) {
                        return false;
                    }
                } elseif ($a !== $b) {
                    return false;
                }
            }

            // 2. District
            if ($cfg['match_district']) {
                $a = self::normText($farm->district);
                $b = self::normText($peer->district);
                if ($a === null || $b === null) {
                    if ($excludeMissing) {
                        return false;
                    }
                } elseif ($a !== $b) {
                    return false;
                }
            }

            // 3. Geographic distance (km)
            if ($cfg['max_distance_km'] !== null) {
                $km = $distances[$peer->id] ?? null;
                if ($km === null) {
                    if ($excludeMissing) {
                        return false;
                    }
                } elseif ($km > (float) $cfg['max_distance_km']) {
                    return false;
                }
            }

            // 4. Elevation (± m)
            if ($cfg['elevation_tolerance_m'] !== null) {
                if ($farm->elevation_m === null || $peer->elevation_m === null) {
                    if ($excludeMissing) {
                        return false;
                    }
                } elseif (abs((float) $farm->elevation_m - (float) $peer->elevation_m) > (float) $cfg['elevation_tolerance_m']) {
                    return false;
                }
            }

            // 5. Area (± %)
            if ($cfg['area_tolerance_pct'] !== null) {
                $a = $farm->area_m2 !== null ? (float) $farm->area_m2 : null;
                $b = $peer->area_m2 !== null ? (float) $peer->area_m2 : null;
                if ($a === null || $a <= 0 || $b === null || $b <= 0) {
                    if ($excludeMissing) {
                        return false;
                    }
                } elseif (abs($b - $a) / $a * 100 > (float) $cfg['area_tolerance_pct']) {
                    return false;
                }
            }

            $peerProfile = $this->profile($peer, $year);

            // 6. Crop
            if ($cfg['match_crop'] && $rootCrop !== null) {
                if (! in_array($rootCrop, $peerProfile['crops'], true)) {
                    return false;
                }
            }

            // 7. Variety
            if ($cfg['match_variety'] && $rootCrop !== null) {
                $targetVars = $targetProfile['varieties'][$rootCrop] ?? [];
                $peerVars = $peerProfile['varieties'][$rootCrop] ?? [];
                if ($targetVars === [] || $peerVars === []) {
                    if ($excludeMissing) {
                        return false;
                    }
                } elseif (array_intersect($targetVars, $peerVars) === []) {
                    return false;
                }
            }

            // 8. Irrigation method
            if ($cfg['match_irrigation_method']) {
                $a = $targetProfile['irrigation_method'];
                $b = $peerProfile['irrigation_method'];
                if ($a === null || $b === null) {
                    if ($excludeMissing) {
                        return false;
                    }
                } elseif ($a !== $b) {
                    return false;
                }
            }

            // 9. Climate: rain (± %), GDD (± %), average temperature (± °C)
            if ($cfg['rain_tolerance_pct'] !== null) {
                if (! self::withinPercent($targetProfile['rain'], $peerProfile['rain'], (float) $cfg['rain_tolerance_pct'], $excludeMissing)) {
                    return false;
                }
            }
            if ($cfg['gdd_tolerance_pct'] !== null) {
                if (! self::withinPercent($targetProfile['gdd'], $peerProfile['gdd'], (float) $cfg['gdd_tolerance_pct'], $excludeMissing)) {
                    return false;
                }
            }
            if ($cfg['temp_tolerance_c'] !== null) {
                $a = $targetProfile['temp_c'];
                $b = $peerProfile['temp_c'];
                if ($a === null || $b === null) {
                    if ($excludeMissing) {
                        return false;
                    }
                } elseif (abs($a - $b) > (float) $cfg['temp_tolerance_c']) {
                    return false;
                }
            }

            // 10. Soil: texture, pH, EC
            if ($cfg['match_soil_texture']) {
                $a = $targetProfile['soil_texture'];
                $b = $peerProfile['soil_texture'];
                if ($a === null || $b === null) {
                    if ($excludeMissing) {
                        return false;
                    }
                } elseif ($a !== $b) {
                    return false;
                }
            }
            if ($cfg['soil_ph_tolerance'] !== null) {
                $a = $targetProfile['soil_ph'];
                $b = $peerProfile['soil_ph'];
                if ($a === null || $b === null) {
                    if ($excludeMissing) {
                        return false;
                    }
                } elseif (abs($a - $b) > (float) $cfg['soil_ph_tolerance']) {
                    return false;
                }
            }
            if ($cfg['soil_ec_tolerance'] !== null) {
                $a = $targetProfile['soil_ec'];
                $b = $peerProfile['soil_ec'];
                if ($a === null || $b === null) {
                    if ($excludeMissing) {
                        return false;
                    }
                } elseif (abs($a - $b) > (float) $cfg['soil_ec_tolerance']) {
                    return false;
                }
            }

            return true;
        })->values();
    }

    /**
     * @param  list<string>  $peerIds
     * @return array<string, float> peer_id => distance in km
     */
    private function distancesKm(Farm $farm, array $peerIds): array
    {
        if ($peerIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($peerIds), '?'));
        $rows = DB::select(
            "SELECT p.id, ST_Distance(f.location::geography, p.location::geography) / 1000.0 AS km
             FROM farms f
             JOIN farms p ON p.id IN ({$placeholders})
             WHERE f.id = ? AND f.location IS NOT NULL AND p.location IS NOT NULL",
            [...$peerIds, $farm->id],
        );

        $map = [];
        foreach ($rows as $row) {
            $map[$row->id] = (float) $row->km;
        }

        return $map;
    }

    /** @return array<string, mixed> */
    private function profile(Farm $farm, ?int $year): array
    {
        $key = $farm->id.'|'.($year ?? 'any');
        if (isset($this->profiles[$key])) {
            return $this->profiles[$key];
        }

        // Crops & varieties grown/harvested on the farm
        $plantCrops = DB::table('plants')
            ->where('farm_id', $farm->id)->whereNull('deleted_at')->whereNotNull('crop_id')
            ->select('crop_id', 'crop_variety_id')->distinct()->get();
        $harvestCrops = DB::table('harvests')
            ->where('farm_id', $farm->id)->whereNull('deleted_at')->whereNull('cancelled_at')->whereNotNull('crop_id')
            ->select('crop_id', 'crop_variety_id')->distinct()->get();
        $unitCrops = DB::table('land_units')
            ->where('farm_id', $farm->id)->whereNull('deleted_at')->whereNotNull('crop_id')
            ->select('crop_id', 'crop_variety_id')->distinct()->get();

        $crops = [];
        $varieties = [];
        foreach ($plantCrops->concat($harvestCrops)->concat($unitCrops) as $row) {
            $rc = $this->rootCropId($row->crop_id);
            if ($rc !== null) {
                $crops[$rc] = true;
                if ($row->crop_variety_id !== null) {
                    $rv = $this->rootVarietyId($row->crop_variety_id);
                    if ($rv !== null) {
                        $varieties[$rc][$rv] = true;
                    }
                }
            }
        }

        // Dominant irrigation method (from active irrigation plans, falling back to waterings)
        $method = DB::table('irrigation_plan_lines as l')
            ->join('irrigation_plans as p', 'p.id', '=', 'l.irrigation_plan_id')
            ->where('p.farm_id', $farm->id)->whereNull('p.deleted_at')->where('p.is_active', true)
            ->selectRaw('l.method, COUNT(*) AS n')->groupBy('l.method')->orderByDesc('n')->value('method');
        if ($method === null) {
            $method = DB::table('waterings')
                ->where('farm_id', $farm->id)->whereNull('deleted_at')->whereNotNull('method')
                ->selectRaw('method, COUNT(*) AS n')->groupBy('method')->orderByDesc('n')->value('method');
        }

        // Climate from weather_days
        $rain = $gdd = $temp = null;
        if ($farm->weather_location_id) {
            $from = $year !== null ? "{$year}-01-01" : now()->subYear()->toDateString();
            $to = $year !== null ? "{$year}-12-31" : now()->toDateString();
            $w = DB::table('weather_days')
                ->where('weather_location_id', $farm->weather_location_id)
                ->whereBetween('date', [$from, $to])
                ->whereNotNull('tmin_c')->whereNotNull('tmax_c')
                ->selectRaw('COUNT(*) AS n, SUM(COALESCE(precip_mm, 0)) AS rain, AVG((tmin_c + tmax_c) / 2.0) AS temp, SUM(GREATEST(0, ((tmin_c + tmax_c) / 2.0) - 10.0)) AS gdd')
                ->first();
            if ($w && (int) $w->n > 0) {
                $rain = (float) $w->rain;
                $temp = (float) $w->temp;
                $gdd = (float) $w->gdd;
            }
        }

        // Latest soil test texture, pH, EC
        $soilTexture = DB::table('lab_tests')
            ->where('farm_id', $farm->id)->whereNull('deleted_at')->where('kind', 'soil')->whereNotNull('texture')
            ->orderByDesc('sampled_on')->orderByDesc('created_at')->value('texture');
        $soilPh = DB::table('lab_test_results as r')
            ->join('lab_tests as t', 't.id', '=', 'r.lab_test_id')
            ->where('t.farm_id', $farm->id)->whereNull('t.deleted_at')->where('t.kind', 'soil')->where('r.measurement', 'ph')
            ->orderByDesc('t.sampled_on')->orderByDesc('t.created_at')->value('r.value');
        $soilEc = DB::table('lab_test_results as r')
            ->join('lab_tests as t', 't.id', '=', 'r.lab_test_id')
            ->where('t.farm_id', $farm->id)->whereNull('t.deleted_at')->where('t.kind', 'soil')->where('r.measurement', 'ec')
            ->orderByDesc('t.sampled_on')->orderByDesc('t.created_at')->value('r.value');

        return $this->profiles[$key] = [
            'crops' => array_keys($crops),
            'varieties' => array_map(fn (array $set) => array_keys($set), $varieties),
            'irrigation_method' => $method ? (string) $method : null,
            'rain' => $rain,
            'gdd' => $gdd,
            'temp_c' => $temp,
            'soil_texture' => $soilTexture ? (string) $soilTexture : null,
            'soil_ph' => $soilPh !== null ? (float) $soilPh : null,
            'soil_ec' => $soilEc !== null ? (float) $soilEc : null,
        ];
    }

    private static function normText(?string $value): ?string
    {
        $trimmed = $value === null ? '' : mb_strtolower(trim($value));

        return $trimmed === '' ? null : $trimmed;
    }

    private static function withinPercent(?float $a, ?float $b, float $pct, bool $excludeMissing): bool
    {
        if ($a === null || $b === null) {
            return ! $excludeMissing;
        }
        $base = max(abs($a), 1.0);

        return (abs($b - $a) / $base * 100.0) <= $pct;
    }
}

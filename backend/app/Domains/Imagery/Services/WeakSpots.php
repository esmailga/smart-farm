<?php

namespace App\Domains\Imagery\Services;

use App\Domains\Farms\Models\Farm;
use App\Domains\Imagery\Models\ImageryScene;
use App\Domains\Imagery\Models\ImageryWeakSpot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Stores the weak spots the imagery worker finds and lists them for the map. */
class WeakSpots
{
    /**
     * Replaces the weak spots of a scene.
     *
     * @param  list<array<string, mixed>>  $areas  clear areas from the worker's response
     */
    public function store(Farm $farm, ImageryScene $scene, array $areas): void
    {
        ImageryWeakSpot::query()->withoutGlobalScopes()->where('imagery_scene_id', $scene->id)->delete();

        $rows = [];
        foreach ($areas as $area) {
            foreach ($area['weak_spots'] ?? [] as $index => $spots) {
                foreach ($spots as $spot) {
                    $rows[] = [
                        'id' => (string) Str::uuid7(), 'land_unit_id' => $area['id'], 'index' => $index,
                        'geometry' => json_encode($spot['geometry']),
                        'area_m2' => (int) $spot['area_m2'], 'value' => (float) $spot['value'], 'usual' => (float) $spot['usual'],
                    ];
                }
            }
        }
        if ($rows === []) {
            return;
        }

        DB::insert(<<<'SQL'
            INSERT INTO imagery_weak_spots
                (id, organization_id, farm_id, land_unit_id, imagery_scene_id, index, geometry, area_m2, value, usual, sync_version, created_at, updated_at)
            SELECT r.id, ?, ?, r.land_unit_id, ?, r.index, ST_SetSRID(ST_GeomFromGeoJSON(r.geometry), 4326), r.area_m2, r.value, r.usual, nextval('sync_version_seq'), now(), now()
            FROM jsonb_to_recordset(?::jsonb) AS r(id uuid, land_unit_id uuid, index text, geometry text, area_m2 integer, value numeric, usual numeric)
            SQL, [$farm->organization_id, $farm->id, $scene->id, json_encode($rows)]);
    }

    /**
     * Weak spots of one index in one scene, largest first. `seen` of the `earlier` clear images of
     * the same area (up to 5, from the 60 days before) also had at least half of the spot weak.
     *
     * @return list<array<string, mixed>>
     */
    public function forScene(Farm $farm, ImageryScene $scene, string $index, bool $canReport): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT s.id, s.land_unit_id, lu.name, s.area_m2, s.value, s.usual, ST_AsGeoJSON(s.geometry, 7) AS geometry,
                   history.earlier, history.seen
            FROM imagery_weak_spots s
            JOIN land_units lu ON lu.id = s.land_unit_id AND lu.deleted_at IS NULL
            CROSS JOIN LATERAL (
                SELECT count(*) AS earlier, count(*) FILTER (WHERE covered.share >= 0.5) AS seen
                FROM (
                    SELECT sc.id FROM imagery_scenes sc
                    JOIN imagery_stats st ON st.imagery_scene_id = sc.id AND st.land_unit_id = s.land_unit_id AND st.index = s.index
                    WHERE sc.farm_id = s.farm_id AND sc.weak_spots_checked
                      AND sc.acquired_at < ?::timestamp AND sc.acquired_at >= ?::timestamp
                    ORDER BY sc.acquired_at DESC LIMIT ?
                ) before
                CROSS JOIN LATERAL (
                    SELECT coalesce(sum(ST_Area(ST_Intersection(e.geometry, s.geometry))), 0) / ST_Area(s.geometry) AS share
                    FROM imagery_weak_spots e
                    WHERE e.imagery_scene_id = before.id AND e.land_unit_id = s.land_unit_id AND e.index = s.index
                      AND ST_Intersects(e.geometry, s.geometry)
                ) covered
            ) history
            WHERE s.farm_id = ? AND s.imagery_scene_id = ? AND s.index = ?
            ORDER BY s.area_m2 DESC, s.id
            SQL, [
            $scene->acquired_at->toDateTimeString(),
            $scene->acquired_at->copy()->subDays((int) config('imagery.weak_spots.history_days'))->toDateTimeString(),
            (int) config('imagery.weak_spots.history_images'),
            $farm->id, $scene->id, $index,
        ]);

        return array_map(fn (object $r) => [
            'id' => $r->id,
            'land_unit_id' => $r->land_unit_id,
            'area' => $r->name,
            'area_m2' => (int) $r->area_m2,
            'value' => (float) $r->value,
            'usual' => (float) $r->usual,
            'earlier' => (int) $r->earlier,
            'seen' => (int) $r->seen,
            'geometry' => json_decode($r->geometry, true),
            'case_url' => $canReport ? route('farms.cases.create', ['farm' => $farm->id, 'land_unit_id' => $r->land_unit_id]) : null,
        ], $rows);
    }
}

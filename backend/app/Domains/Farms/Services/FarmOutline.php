<?php

namespace App\Domains\Farms\Services;

use App\Domains\Farms\Models\Farm;
use Clickbar\Magellan\Data\Geometries\MultiPolygon;
use Clickbar\Magellan\Data\Geometries\Polygon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The farm's own outline (any shape, also several separate pieces), drawn on the map
 * or read from a GeoJSON / KML file. Its area becomes the farm's area.
 */
class FarmOutline
{
    public function __construct(
        private readonly GeoJson $geo,
        private readonly GeoFileReader $reader,
    ) {}

    /** @param  array<string, mixed>|null  $geometry  a GeoJSON Polygon or MultiPolygon; null removes the outline */
    public function set(Farm $farm, ?array $geometry): Farm
    {
        if ($geometry === null) {
            $farm->forceFill(['boundary' => null, 'area_m2' => null])->save();

            return $farm;
        }

        $shape = $this->geo->toGeometry($geometry, GeoJson::AREA_TYPES);
        $farm->forceFill(['boundary' => $shape instanceof Polygon ? MultiPolygon::make([$shape]) : $shape])->save();
        $area = DB::selectOne('SELECT ST_Area(boundary::geography) AS m2 FROM farms WHERE id = ?', [$farm->id])->m2;
        $farm->forceFill(['area_m2' => $area !== null ? round((float) $area, 2) : null])->save();

        return $farm;
    }

    /**
     * Every area in the file, joined into one outline.
     *
     * @return array{geometry: array<string, mixed>, pieces: int, area_m2: float}
     */
    public function fromFile(UploadedFile $file): array
    {
        $shapes = array_values(array_filter(
            $this->reader->read($file),
            fn (array $f) => in_array($f['geometry']['type'] ?? null, GeoJson::AREA_TYPES, true),
        ));
        if ($shapes === []) {
            throw ValidationException::withMessages(['file' => __('messages.import_no_areas')]);
        }
        foreach ($shapes as $shape) {
            $this->geo->toGeometry($shape['geometry'], GeoJson::AREA_TYPES, 'file');
        }

        $json = json_encode(array_map(fn (array $s) => $s['geometry'], $shapes));
        $row = DB::selectOne(<<<'SQL'
            SELECT ST_AsGeoJSON(u, 7) AS geometry, ST_NumGeometries(u) AS pieces, ST_Area(u::geography) AS m2 FROM (
                SELECT ST_Multi(ST_UnaryUnion(ST_Collect(ST_SetSRID(ST_GeomFromGeoJSON(g::text), 4326)))) AS u
                FROM jsonb_array_elements(?::jsonb) AS g
            ) x
            SQL, [$json]);

        return ['geometry' => json_decode($row->geometry, true), 'pieces' => (int) $row->pieces, 'area_m2' => round((float) $row->m2, 2)];
    }
}

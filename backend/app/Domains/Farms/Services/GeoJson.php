<?php

namespace App\Domains\Farms\Services;

use Clickbar\Magellan\Data\Geometries\Geometry;
use Clickbar\Magellan\Data\Geometries\Point;
use Clickbar\Magellan\IO\Parser\Geojson\GeojsonParser;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Turns GeoJSON from the browser or from imported files into validated geometries
 * (WGS 84, longitude/latitude), with translated error messages.
 */
class GeoJson
{
    public const AREA_TYPES = ['Polygon', 'MultiPolygon'];

    public const LINE_TYPES = ['LineString'];

    public function __construct(private readonly GeojsonParser $parser) {}

    /**
     * @param  array<string, mixed>|null  $input  a GeoJSON geometry (or Feature)
     * @param  list<string>  $allowedTypes
     */
    public function toGeometry(?array $input, array $allowedTypes, string $field = 'geometry'): Geometry
    {
        if (($input['type'] ?? null) === 'Feature') {
            $input = is_array($input['geometry'] ?? null) ? $input['geometry'] : null;
        }

        $type = $input['type'] ?? null;
        if (! is_string($type) || ! in_array($type, $allowedTypes, true)) {
            throw ValidationException::withMessages([$field => __('messages.geometry_wrong_type')]);
        }

        $coordinates = $input['coordinates'] ?? null;
        if (! is_array($coordinates) || ! $this->coordinatesAreValid($type, $coordinates)) {
            throw ValidationException::withMessages([$field => __('messages.geometry_invalid')]);
        }

        $normalized = ['type' => $type, 'coordinates' => $this->closeRings($type, $coordinates)];

        try {
            $geometry = $this->parser->parse($normalized);
        } catch (Throwable) {
            throw ValidationException::withMessages([$field => __('messages.geometry_invalid')]);
        }

        $valid = DB::selectOne('SELECT ST_IsValid(ST_GeomFromGeoJSON(?)) AS ok', [json_encode($normalized)]);
        if (! $valid?->ok) {
            throw ValidationException::withMessages([$field => __('messages.geometry_self_intersects')]);
        }

        return $geometry;
    }

    public function point(float $longitude, float $latitude): Point
    {
        return Point::makeGeodetic($latitude, $longitude);
    }

    public static function validLongitude(mixed $value): bool
    {
        return is_numeric($value) && (float) $value >= -180 && (float) $value <= 180;
    }

    public static function validLatitude(mixed $value): bool
    {
        return is_numeric($value) && (float) $value >= -90 && (float) $value <= 90;
    }

    /** @param array<mixed> $coordinates */
    private function coordinatesAreValid(string $type, array $coordinates): bool
    {
        $position = fn (mixed $p): bool => is_array($p) && count($p) >= 2
            && self::validLongitude($p[0] ?? null) && self::validLatitude($p[1] ?? null);

        $line = fn (mixed $l, int $min): bool => is_array($l) && count($l) >= $min
            && array_reduce($l, fn (bool $ok, mixed $p) => $ok && $position($p), true);

        // A ring needs three distinct corners; the closing point is added if missing.
        $polygon = fn (mixed $rings): bool => is_array($rings) && $rings !== []
            && array_reduce($rings, fn (bool $ok, mixed $r) => $ok && $line($r, 3), true);

        return match ($type) {
            'Point' => $position($coordinates),
            'LineString' => $line($coordinates, 2),
            'Polygon' => $polygon($coordinates),
            'MultiPolygon' => $coordinates !== []
                && array_reduce($coordinates, fn (bool $ok, mixed $p) => $ok && $polygon($p), true),
            default => false,
        };
    }

    /**
     * @param  array<mixed>  $coordinates
     * @return array<mixed>
     */
    private function closeRings(string $type, array $coordinates): array
    {
        $close = function (array $ring): array {
            $ring = array_map(fn (array $p) => [(float) $p[0], (float) $p[1]], array_values($ring));
            if ($ring[0] !== $ring[count($ring) - 1]) {
                $ring[] = $ring[0];
            }

            return $ring;
        };

        return match ($type) {
            'Polygon' => array_map($close, array_values($coordinates)),
            'MultiPolygon' => array_map(fn (array $p) => array_map($close, array_values($p)), array_values($coordinates)),
            'LineString' => array_map(fn (array $p) => [(float) $p[0], (float) $p[1]], array_values($coordinates)),
            default => [(float) $coordinates[0], (float) $coordinates[1]],
        };
    }
}

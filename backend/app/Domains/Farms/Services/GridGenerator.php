<?php

namespace App\Domains\Farms\Services;

use Illuminate\Validation\ValidationException;

/**
 * Lays out an orchard inside a polygon: rows every `rowSpacing` metres along a
 * compass bearing, a plant every `plantSpacing` metres along each row, kept
 * `margin` metres inside the edge. The triangular pattern shifts every other row
 * by half a spacing (quincunx).
 *
 * Works in a local flat projection around the polygon, which is accurate to well
 * under a centimetre per 100 m at farm scale.
 */
class GridGenerator
{
    private const EARTH_RADIUS = 6378137.0;

    public const PATTERNS = ['rectangular', 'triangular'];

    /**
     * @param  list<list<array{0: float, 1: float}>>  $rings  polygon rings in [lon, lat]; first = outer, others = holes
     * @return list<array{longitude: float, latitude: float, row_no: int, position_no: int}>
     */
    public function generate(
        array $rings,
        float $rowSpacing,
        float $plantSpacing,
        float $bearing = 0.0,
        float $margin = 0.0,
        string $pattern = 'rectangular',
        int $maxPoints = PlantPlacement::MAX_BATCH,
    ): array {
        $outer = $rings[0];
        $lon0 = array_sum(array_column($outer, 0)) / count($outer);
        $lat0 = array_sum(array_column($outer, 1)) / count($outer);
        $cosLat = cos(deg2rad($lat0));

        $theta = deg2rad($bearing);
        $d = [sin($theta), cos($theta)];   // along the row (x = east, y = north)
        $n = [cos($theta), -sin($theta)];  // across rows

        // Rings in (u = along row, v = across rows) metres.
        $local = array_map(fn (array $ring) => array_map(function (array $p) use ($lon0, $lat0, $cosLat, $d, $n): array {
            $x = deg2rad($p[0] - $lon0) * self::EARTH_RADIUS * $cosLat;
            $y = deg2rad($p[1] - $lat0) * self::EARTH_RADIUS;

            return [$x * $d[0] + $y * $d[1], $x * $n[0] + $y * $n[1]];
        }, $ring), $rings);

        $us = array_column($local[0], 0);
        $vs = array_column($local[0], 1);
        [$uMin, $uMax, $vMin, $vMax] = [min($us), max($us), min($vs), max($vs)];

        $estimate = (($uMax - $uMin) / $plantSpacing + 1) * (($vMax - $vMin) / $rowSpacing + 1);
        if ($estimate > $maxPoints * 4) {
            throw ValidationException::withMessages(['plant_spacing' => __('messages.too_many_plants', ['max' => $maxPoints])]);
        }

        $points = [];
        $rowNo = 0;
        for ($k = 0, $v = $vMin + $margin; $v <= $vMax - $margin + 1e-9; $k++, $v = $vMin + $margin + $k * $rowSpacing) {
            $shift = ($pattern === 'triangular' && $k % 2 === 1) ? $plantSpacing / 2 : 0.0;
            $inRow = [];
            for ($j = 0, $u = $uMin + $margin + $shift; $u <= $uMax - $margin + 1e-9; $j++, $u = $uMin + $margin + $shift + $j * $plantSpacing) {
                if (! $this->inside([$u, $v], $local)) {
                    continue;
                }
                if ($margin > 0 && $this->distanceToEdges([$u, $v], $local) < $margin - 1e-6) {
                    continue;
                }
                $inRow[] = [$u, $v];
            }

            if ($inRow === []) {
                continue;
            }

            $rowNo++;
            foreach ($inRow as $i => [$pu, $pv]) {
                if (count($points) >= $maxPoints) {
                    throw ValidationException::withMessages(['plant_spacing' => __('messages.too_many_plants', ['max' => $maxPoints])]);
                }
                $x = $pu * $d[0] + $pv * $n[0];
                $y = $pu * $d[1] + $pv * $n[1];
                $points[] = [
                    'longitude' => round($lon0 + rad2deg($x / (self::EARTH_RADIUS * $cosLat)), 8),
                    'latitude' => round($lat0 + rad2deg($y / self::EARTH_RADIUS), 8),
                    'row_no' => $rowNo,
                    'position_no' => $i + 1,
                ];
            }
        }

        return $points;
    }

    /** @param list<list<array{0: float, 1: float}>> $rings */
    private function inside(array $p, array $rings): bool
    {
        $inside = false;
        foreach ($rings as $ring) {
            $count = count($ring);
            for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
                [$xi, $yi] = $ring[$i];
                [$xj, $yj] = $ring[$j];
                if ((($yi > $p[1]) !== ($yj > $p[1]))
                    && ($p[0] < ($xj - $xi) * ($p[1] - $yi) / (($yj - $yi) ?: 1e-12) + $xi)) {
                    $inside = ! $inside; // holes flip it back, even-odd rule
                }
            }
        }

        return $inside;
    }

    /** @param list<list<array{0: float, 1: float}>> $rings */
    private function distanceToEdges(array $p, array $rings): float
    {
        $min = INF;
        foreach ($rings as $ring) {
            $count = count($ring);
            for ($i = 0; $i < $count - 1; $i++) {
                $min = min($min, $this->segmentDistance($p, $ring[$i], $ring[$i + 1]));
            }
        }

        return $min;
    }

    private function segmentDistance(array $p, array $a, array $b): float
    {
        $dx = $b[0] - $a[0];
        $dy = $b[1] - $a[1];
        $lengthSq = $dx * $dx + $dy * $dy;
        $t = $lengthSq > 0 ? max(0, min(1, (($p[0] - $a[0]) * $dx + ($p[1] - $a[1]) * $dy) / $lengthSq)) : 0;

        return hypot($p[0] - ($a[0] + $t * $dx), $p[1] - ($a[1] + $t * $dy));
    }
}

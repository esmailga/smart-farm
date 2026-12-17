import type { Geometry } from '../types/farm';

/**
 * Rounds the corners of an area with Chaikin's corner cutting: every corner is
 * replaced by two points a quarter of the way along its sides, twice over. The
 * outline keeps its shape but sharp corners become curves. Rows (lines) and points
 * are returned unchanged.
 */
export function smoothCorners(geometry: Geometry, iterations = 2): Geometry {
    const ring = (points: number[][]): number[][] => {
        let current = points.slice(0, -1); // rings repeat the first point at the end
        for (let n = 0; n < iterations; n++) {
            const next: number[][] = [];
            current.forEach((p, i) => {
                const q = current[(i + 1) % current.length];
                next.push([0.75 * p[0] + 0.25 * q[0], 0.75 * p[1] + 0.25 * q[1]]);
                next.push([0.25 * p[0] + 0.75 * q[0], 0.25 * p[1] + 0.75 * q[1]]);
            });
            current = next;
        }
        return [...current, current[0]];
    };

    if (geometry.type === 'Polygon') {
        return { type: 'Polygon', coordinates: geometry.coordinates.map(ring) };
    }
    if (geometry.type === 'MultiPolygon') {
        return { type: 'MultiPolygon', coordinates: geometry.coordinates.map((polygon) => polygon.map(ring)) };
    }
    return geometry;
}

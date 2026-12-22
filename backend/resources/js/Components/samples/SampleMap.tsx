import * as maplibregl from 'maplibre-gl';
import 'maplibre-gl/dist/maplibre-gl.css';
import workerUrl from 'maplibre-gl/dist/maplibre-gl-worker.mjs?url';
import { useEffect, useRef } from 'react';
import { useTranslation } from '../../lib/i18n';
import { mapLocale } from '../../lib/mapLocale';
import type { Geometry, MapConfig } from '../../types/farm';

export interface SamplePoint {
    lng: number;
    lat: number;
}

interface Props {
    config: MapConfig;
    area: Geometry | null;
    points: SamplePoint[];
    label: string;
    /** Called when the map is tapped; leave out to only show the spots. */
    onAdd?: (point: SamplePoint) => void;
}

maplibregl.setWorkerUrl(workerUrl);

function eachPosition(coordinates: unknown, visit: (position: [number, number]) => void): void {
    if (!Array.isArray(coordinates)) return;
    if (typeof coordinates[0] === 'number') visit([coordinates[0], coordinates[1] as number]);
    else coordinates.forEach((c) => eachPosition(c, visit));
}

/** The area being sampled with numbered spots where soil or leaves were taken. */
export default function SampleMap({ config, area, points, label, onAdd }: Props) {
    const { t } = useTranslation();
    const container = useRef<HTMLDivElement>(null);
    const mapRef = useRef<maplibregl.Map | null>(null);
    const markers = useRef<maplibregl.Marker[]>([]);
    const add = useRef(onAdd);
    add.current = onAdd;
    const start = useRef({ config, area, points });

    useEffect(() => {
        if (!container.current) return;
        const { config, area, points } = start.current;
        const basemap = config.basemap;
        const map = new maplibregl.Map({
            locale: mapLocale(t),
            container: container.current,
            style: {
                version: 8,
                sources: { base: { type: 'raster', tiles: [basemap.tiles], tileSize: 256, maxzoom: basemap.max_zoom, attribution: basemap.attribution } },
                layers: [{ id: 'base', type: 'raster', source: 'base' }],
            },
            center: config.default_center,
            zoom: config.default_zoom,
            maxZoom: 22,
            attributionControl: { compact: true },
        });
        mapRef.current = map;
        map.addControl(new maplibregl.NavigationControl({ showCompass: false }));

        const bounds = new maplibregl.LngLatBounds();
        eachPosition(area && 'coordinates' in area ? area.coordinates : [], (p) => bounds.extend(p));
        points.forEach((p) => bounds.extend([p.lng, p.lat]));
        if (!bounds.isEmpty()) map.fitBounds(bounds, { padding: 32, maxZoom: 19, duration: 0 });

        map.on('load', () => {
            if (!area) return;
            map.addSource('area', { type: 'geojson', data: { type: 'Feature', properties: {}, geometry: area as GeoJSON.Geometry } });
            map.addLayer({ id: 'area-fill', type: 'fill', source: 'area', filter: ['==', ['geometry-type'], 'Polygon'], paint: { 'fill-color': '#22c55e', 'fill-opacity': 0.15 } });
            map.addLayer({ id: 'area-line', type: 'line', source: 'area', paint: { 'line-color': '#ffffff', 'line-width': 2.5 } });
        });
        map.on('click', (e) => add.current?.({ lng: e.lngLat.lng, lat: e.lngLat.lat }));

        return () => {
            map.remove();
            mapRef.current = null;
        };
    }, []);

    useEffect(() => {
        const map = mapRef.current;
        if (!map) return;
        markers.current.forEach((m) => m.remove());
        markers.current = points.map((p, i) => {
            const el = document.createElement('div');
            el.className = 'flex size-6 items-center justify-center rounded-full border-2 border-white bg-green-700 text-xs font-semibold text-white shadow';
            el.textContent = String(i + 1);
            return new maplibregl.Marker({ element: el }).setLngLat([p.lng, p.lat]).addTo(map);
        });
        const last = points[points.length - 1];
        if (last && !map.getBounds().contains([last.lng, last.lat])) map.easeTo({ center: [last.lng, last.lat], zoom: Math.max(map.getZoom(), 17) });
    }, [points]);

    return <div ref={container} role="region" aria-label={label} dir="ltr" className="h-72 w-full overflow-hidden rounded-lg border border-stone-200 sm:h-96" />;
}

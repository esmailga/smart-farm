import * as maplibregl from 'maplibre-gl';
import type { GeoJSONSource, Map as MapLibreMap, MapMouseEvent } from 'maplibre-gl';
import 'maplibre-gl/dist/maplibre-gl.css';
// MapLibre loads its worker from a file next to its own module; once bundled that
// file must be emitted by Vite and pointed to explicitly.
import workerUrl from 'maplibre-gl/dist/maplibre-gl-worker.mjs?url';
import { useEffect, useRef, useState } from 'react';
import { TerraDraw, TerraDrawLineStringMode, TerraDrawPointMode, TerraDrawPolygonMode, TerraDrawSelectMode, type GeoJSONStoreFeatures } from 'terra-draw';
import { TerraDrawMapLibreGLAdapter } from 'terra-draw-maplibre-gl-adapter';
import type { Bounds, Geometry, MapConfig, MapFeatures } from '../../types/farm';

/** What a click on the map does right now. */
export type DrawMode = 'none' | 'polygon' | 'linestring' | 'point' | 'edit';

export interface MapFocus {
    key: number;
    bounds?: Bounds;
    center?: [number, number];
}

interface Props {
    config: MapConfig;
    initialBounds: Bounds | null;
    features: MapFeatures | null;
    basemap: 'satellite' | 'streets';
    drawMode: DrawMode;
    /** Shape loaded for editing when drawMode is "edit". */
    editGeometry: Geometry | null;
    highlightUnitId: string | null;
    activePlantId: string | null;
    selectedPlantIds: string[];
    preview: [number, number][] | null;
    focus: MapFocus | null;
    dir: 'rtl' | 'ltr';
    onDrawn: (geometry: Geometry) => void;
    onEditChange: (geometry: Geometry) => void;
    onPlantClick: (id: string) => void;
    onUnitClick: (id: string) => void;
}

maplibregl.setWorkerUrl(workerUrl);

const EMPTY: GeoJSON.FeatureCollection = { type: 'FeatureCollection', features: [] };
const DRAW_COLOR = '#facc15';

/** Labels are drawn as HTML so Arabic text is shaped by the browser (no glyph server needed). */
const LABEL_MIN_ZOOM = 15;

export default function FarmMap(props: Props) {
    const container = useRef<HTMLDivElement>(null);
    const mapRef = useRef<MapLibreMap | null>(null);
    const drawRef = useRef<TerraDraw | null>(null);
    const labelsRef = useRef<maplibregl.Marker[]>([]);
    const [ready, setReady] = useState(false);
    // The click that finishes a drawing must not also select what is under it.
    const lastFinish = useRef(0);

    // Latest callbacks and mode, read from map event handlers set up once.
    const latest = useRef(props);
    latest.current = props;

    useEffect(() => {
        if (!container.current) return;
        const { config, initialBounds, basemap, dir } = latest.current;

        const map = new maplibregl.Map({
            container: container.current,
            style: {
                version: 8,
                sources: {
                    satellite: { type: 'raster', tiles: [config.basemaps.satellite.tiles], tileSize: 256, maxzoom: config.basemaps.satellite.max_zoom, attribution: config.basemaps.satellite.attribution },
                    streets: { type: 'raster', tiles: [config.basemaps.streets.tiles], tileSize: 256, maxzoom: config.basemaps.streets.max_zoom, attribution: config.basemaps.streets.attribution },
                },
                layers: [
                    { id: 'satellite', type: 'raster', source: 'satellite', layout: { visibility: basemap === 'satellite' ? 'visible' : 'none' } },
                    { id: 'streets', type: 'raster', source: 'streets', layout: { visibility: basemap === 'streets' ? 'visible' : 'none' } },
                ],
            },
            center: config.default_center,
            zoom: config.default_zoom,
            maxZoom: 22,
            attributionControl: { compact: true },
        });
        mapRef.current = map;

        map.addControl(new maplibregl.NavigationControl({ visualizePitch: false }), dir === 'rtl' ? 'top-left' : 'top-right');
        map.addControl(new maplibregl.ScaleControl({ unit: 'metric' }), dir === 'rtl' ? 'bottom-right' : 'bottom-left');
        map.addControl(new maplibregl.GeolocateControl({ positionOptions: { enableHighAccuracy: true } }), dir === 'rtl' ? 'top-left' : 'top-right');

        if (initialBounds) {
            map.fitBounds(initialBounds, { padding: 40, maxZoom: 19, duration: 0 });
        }

        map.on('load', () => {
            map.addSource('units', { type: 'geojson', data: EMPTY, promoteId: 'id' });
            map.addSource('plants', { type: 'geojson', data: EMPTY });
            map.addSource('selection', { type: 'geojson', data: EMPTY });
            map.addSource('preview', { type: 'geojson', data: EMPTY });

            map.addLayer({
                id: 'units-fill',
                type: 'fill',
                source: 'units',
                filter: ['==', ['geometry-type'], 'Polygon'],
                paint: { 'fill-color': ['get', 'color'], 'fill-opacity': ['case', ['boolean', ['feature-state', 'highlight'], false], 0.4, 0.18] },
            });
            map.addLayer({
                id: 'units-line',
                type: 'line',
                source: 'units',
                paint: {
                    'line-color': ['get', 'color'],
                    'line-width': ['case', ['boolean', ['feature-state', 'highlight'], false], 4, ['==', ['geometry-type'], 'LineString'], 3, 2],
                },
            });
            map.addLayer({
                id: 'plants',
                type: 'circle',
                source: 'plants',
                paint: {
                    'circle-color': ['get', 'color'],
                    'circle-radius': ['interpolate', ['linear'], ['zoom'], 13, 1.5, 17, 4, 20, 8, 22, 12],
                    'circle-stroke-color': '#ffffff',
                    'circle-stroke-width': ['interpolate', ['linear'], ['zoom'], 15, 0, 17, 1, 20, 2],
                },
            });
            map.addLayer({
                id: 'selection',
                type: 'circle',
                source: 'selection',
                paint: {
                    'circle-color': 'rgba(0,0,0,0)',
                    'circle-radius': ['interpolate', ['linear'], ['zoom'], 13, 4, 17, 7, 20, 12, 22, 16],
                    'circle-stroke-color': DRAW_COLOR,
                    'circle-stroke-width': 3,
                },
            });
            map.addLayer({
                id: 'preview',
                type: 'circle',
                source: 'preview',
                paint: {
                    'circle-color': '#38bdf8',
                    'circle-radius': ['interpolate', ['linear'], ['zoom'], 13, 1.5, 17, 4, 20, 8],
                    'circle-stroke-color': '#0c4a6e',
                    'circle-stroke-width': 1,
                },
            });

            const draw = new TerraDraw({
                adapter: new TerraDrawMapLibreGLAdapter({ map }),
                modes: [
                    new TerraDrawPolygonMode({ styles: { fillColor: DRAW_COLOR, outlineColor: DRAW_COLOR, closingPointColor: DRAW_COLOR, fillOpacity: 0.25, outlineWidth: 3 } }),
                    new TerraDrawLineStringMode({ styles: { lineStringColor: DRAW_COLOR, lineStringWidth: 4, closingPointColor: DRAW_COLOR } }),
                    new TerraDrawPointMode({ styles: { pointColor: DRAW_COLOR, pointWidth: 7, pointOutlineColor: '#000000', pointOutlineWidth: 1 } }),
                    new TerraDrawSelectMode({
                        flags: {
                            polygon: { feature: { draggable: true, coordinates: { midpoints: true, draggable: true, deletable: true } } },
                            linestring: { feature: { draggable: true, coordinates: { midpoints: true, draggable: true, deletable: true } } },
                        },
                        styles: { selectedPolygonColor: DRAW_COLOR, selectedPolygonOutlineColor: DRAW_COLOR, selectedLineStringColor: DRAW_COLOR, selectionPointColor: DRAW_COLOR },
                    }),
                ],
            });
            draw.start();
            draw.setMode('static');

            draw.on('finish', (id) => {
                lastFinish.current = Date.now();
                const { drawMode } = latest.current;
                const feature = draw.getSnapshotFeature(id);
                if (!feature) return;
                if (drawMode === 'edit') {
                    latest.current.onEditChange(feature.geometry as Geometry);
                    return;
                }
                latest.current.onDrawn(feature.geometry as Geometry);
                // Remove the sketch: the saved shape comes back from the server.
                setTimeout(() => {
                    if (draw.hasFeature(id)) draw.removeFeatures([id]);
                }, 0);
            });

            draw.on('change', (ids, type) => {
                if (latest.current.drawMode !== 'edit' || type === 'delete') return;
                const feature = ids.length ? draw.getSnapshotFeature(ids[0]) : undefined;
                if (feature && feature.properties?.mode !== 'select') {
                    latest.current.onEditChange(feature.geometry as Geometry);
                }
            });

            drawRef.current = draw;
            setReady(true);
        });

        const onClick = (event: MapMouseEvent) => {
            if (latest.current.drawMode !== 'none' || Date.now() - lastFinish.current < 400) return;
            const box: [[number, number], [number, number]] = [
                [event.point.x - 6, event.point.y - 6],
                [event.point.x + 6, event.point.y + 6],
            ];
            const plant = map.queryRenderedFeatures(box, { layers: ['plants'] })[0];
            if (plant) {
                latest.current.onPlantClick(String(plant.properties.id));
                return;
            }
            const unit = map.queryRenderedFeatures(event.point, { layers: ['units-fill', 'units-line'] })[0];
            if (unit) latest.current.onUnitClick(String(unit.properties.id));
        };
        map.on('click', onClick);

        map.on('mousemove', (event: MapMouseEvent) => {
            if (latest.current.drawMode !== 'none') return;
            const hit = map.queryRenderedFeatures(event.point, { layers: ['plants', 'units-fill', 'units-line'] }).length > 0;
            map.getCanvas().style.cursor = hit ? 'pointer' : '';
        });

        const toggleLabels = () => {
            const show = map.getZoom() >= LABEL_MIN_ZOOM;
            labelsRef.current.forEach((marker) => marker.getElement().classList.toggle('hidden', !show));
        };
        map.on('zoomend', toggleLabels);

        return () => {
            drawRef.current?.stop();
            drawRef.current = null;
            map.remove();
            mapRef.current = null;
        };
    }, []);

    // Data
    useEffect(() => {
        const map = mapRef.current;
        if (!ready || !map || !props.features) return;
        (map.getSource('units') as GeoJSONSource).setData(props.features.land_units);
        (map.getSource('plants') as GeoJSONSource).setData(props.features.plants);

        labelsRef.current.forEach((marker) => marker.remove());
        labelsRef.current = props.features.land_units.features
            .filter((feature) => feature.properties.label_point && feature.properties.type !== 'row')
            .map((feature) => {
                const element = document.createElement('div');
                element.className = 'pointer-events-none rounded bg-black/55 px-1.5 py-0.5 text-xs font-medium text-white';
                element.textContent = feature.properties.name;
                element.classList.toggle('hidden', map.getZoom() < LABEL_MIN_ZOOM);
                return new maplibregl.Marker({ element }).setLngLat(feature.properties.label_point as [number, number]).addTo(map);
            });
    }, [ready, props.features]);

    // Basemap
    useEffect(() => {
        const map = mapRef.current;
        if (!ready || !map) return;
        map.setLayoutProperty('satellite', 'visibility', props.basemap === 'satellite' ? 'visible' : 'none');
        map.setLayoutProperty('streets', 'visibility', props.basemap === 'streets' ? 'visible' : 'none');
    }, [ready, props.basemap]);

    // Drawing mode and the shape being edited
    useEffect(() => {
        const draw = drawRef.current;
        const map = mapRef.current;
        if (!ready || !draw || !map) return;

        draw.clear();
        map.getCanvas().style.cursor = '';

        if (props.drawMode === 'edit' && props.editGeometry) {
            const mode = props.editGeometry.type === 'LineString' ? 'linestring' : 'polygon';
            const feature = { id: crypto.randomUUID(), type: 'Feature', geometry: props.editGeometry, properties: { mode } } as GeoJSONStoreFeatures;
            const [result] = draw.addFeatures([feature]);
            draw.setMode('select');
            if (result?.valid) draw.selectFeature(result.id as string);
            return;
        }

        draw.setMode(props.drawMode === 'none' || props.drawMode === 'edit' ? 'static' : props.drawMode);
        if (props.drawMode !== 'none') map.getCanvas().style.cursor = 'crosshair';
    }, [ready, props.drawMode, props.editGeometry]);

    // Highlighted land unit
    useEffect(() => {
        const map = mapRef.current;
        const id = props.highlightUnitId;
        if (!ready || !map || !id) return;
        map.setFeatureState({ source: 'units', id }, { highlight: true });
        return () => {
            if (map.getSource('units')) map.setFeatureState({ source: 'units', id }, { highlight: false });
        };
    }, [ready, props.highlightUnitId, props.features]);

    // Selected and active plants
    useEffect(() => {
        const map = mapRef.current;
        if (!ready || !map) return;
        const ids = new Set(props.selectedPlantIds);
        if (props.activePlantId) ids.add(props.activePlantId);
        const features = (props.features?.plants.features ?? []).filter((f) => ids.has(f.properties.id));
        (map.getSource('selection') as GeoJSONSource).setData({ type: 'FeatureCollection', features });
    }, [ready, props.selectedPlantIds, props.activePlantId, props.features]);

    // Grid / import preview
    useEffect(() => {
        const map = mapRef.current;
        if (!ready || !map) return;
        (map.getSource('preview') as GeoJSONSource).setData({
            type: 'FeatureCollection',
            features: (props.preview ?? []).map((coordinates) => ({ type: 'Feature', geometry: { type: 'Point', coordinates }, properties: {} })),
        });
    }, [ready, props.preview]);

    // Fly to a unit, plant or bounds
    useEffect(() => {
        const map = mapRef.current;
        if (!ready || !map || !props.focus) return;
        if (props.focus.bounds) {
            map.fitBounds(props.focus.bounds, { padding: 60, maxZoom: 20 });
        } else if (props.focus.center) {
            map.flyTo({ center: props.focus.center, zoom: Math.max(map.getZoom(), 19) });
        }
    }, [ready, props.focus]);

    return <div ref={container} className="h-full w-full" />;
}

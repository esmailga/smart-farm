import * as maplibregl from 'maplibre-gl';
import type { GeoJSONSource, Map as MapLibreMap, MapMouseEvent, MapTouchEvent } from 'maplibre-gl';
import 'maplibre-gl/dist/maplibre-gl.css';
// MapLibre loads its worker from a file next to its own module; once bundled that
// file must be emitted by Vite and pointed to explicitly.
import workerUrl from 'maplibre-gl/dist/maplibre-gl-worker.mjs?url';
import { useEffect, useRef, useState } from 'react';
import { TerraDraw, TerraDrawFreehandMode, TerraDrawLineStringMode, TerraDrawPointMode, TerraDrawPolygonMode, TerraDrawSelectMode, type GeoJSONStoreFeatures } from 'terra-draw';
import { TerraDrawMapLibreGLAdapter } from 'terra-draw-maplibre-gl-adapter';
import { ExpandControl } from '../../lib/expandControl';
import { useTranslation } from '../../lib/i18n';
import { mapLocale } from '../../lib/mapLocale';
import type { Bounds, Geometry, MapConfig, MapFeatures, PlantFeatureProperties } from '../../types/farm';

/**
 * What a click on the map does right now. "freehand": hold and drag (or click, move and
 * click) along an edge to draw an area of any shape. "drag": plants can be dragged to new positions.
 */
export type DrawMode = 'none' | 'polygon' | 'freehand' | 'linestring' | 'point' | 'edit' | 'drag';

export interface PlantPosition {
    id: string;
    longitude: number;
    latitude: number;
}

/** A satellite index image laid over the farm (corners: top-left, top-right, bottom-right, bottom-left). */
export interface MapOverlay {
    url: string;
    coordinates: [number, number][];
}

export interface MapFocus {
    key: number;
    bounds?: Bounds;
    center?: [number, number];
    /** Keep clear of the layer panel at the top of the map's start side. */
    besidePanel?: boolean;
}

interface Props {
    config: MapConfig;
    initialBounds: Bounds | null;
    initialView?: { center: [number, number]; zoom: number } | null;
    lockedBounds?: Bounds | null;
    lockedMinZoom?: number | null;
    farmLocation?: { latitude: number; longitude: number } | null;
    features: MapFeatures | null;
    drawMode: DrawMode;
    /** Shape loaded for editing when drawMode is "edit". */
    editGeometry: Geometry | null;
    highlightUnitId: string | null;
    /** Areas shown as related to the selected item (e.g. the areas a valve waters). */
    relatedUnitIds: string[];
    activeAssetId: string | null;
    activePlantId: string | null;
    selectedPlantIds: string[];
    preview: [number, number][] | null;
    focus: MapFocus | null;
    overlay?: MapOverlay | null;
    /** Weak spots of the satellite image, outlined in red. */
    weakSpots: { id: string; geometry: Geometry }[];
    activeSpotId: string | null;
    dir: 'rtl' | 'ltr';
    /** The map takes the whole page. */
    expanded: boolean;
    onToggleExpanded: () => void;
    onViewChange?: (view: { latitude: number; longitude: number; zoom: number }) => void;
    onDrawn: (geometry: Geometry) => void;
    onEditChange: (geometry: Geometry) => void;
    onPlantClick: (id: string) => void;
    onUnitClick: (id: string) => void;
    onAssetClick: (id: string) => void;
    onSpotClick: (id: string) => void;
    /** Content of the small box shown while hovering a plant. */
    describePlant: (plant: PlantFeatureProperties) => HTMLElement;
    /** Plants dropped at new positions in "drag" mode. */
    onPlantsMoved: (positions: PlantPosition[]) => void;
}

maplibregl.setWorkerUrl(workerUrl);

const EMPTY: GeoJSON.FeatureCollection = { type: 'FeatureCollection', features: [] };
const DRAW_COLOR = '#facc15';

/** Labels are drawn as HTML so Arabic text is shaped by the browser (no glyph server needed). */
const LABEL_MIN_ZOOM = 15;

/** Shows the areas' names that have room, outer areas first; the others appear when zooming in. */
function placeLabels(map: maplibregl.Map, labels: maplibregl.Marker[]) {
    const near = map.getZoom() >= LABEL_MIN_ZOOM;
    labels.forEach((marker) => marker.getElement().classList.toggle('hidden', !near));
    if (!near) return;
    // Measured together before any is hidden, so that the browser lays the page out once.
    const boxes = labels.map((marker) => {
        const { x, y } = map.project(marker.getLngLat());
        const { offsetWidth: width, offsetHeight: height } = marker.getElement();
        return { marker, left: x - width / 2, right: x + width / 2, top: y - height / 2, bottom: y + height / 2 };
    });
    const shown: typeof boxes = [];
    boxes.forEach((box) => {
        const taken = shown.some((s) => box.left < s.right + 2 && s.left < box.right + 2 && box.top < s.bottom + 2 && s.top < box.bottom + 2);
        if (taken) box.marker.getElement().classList.add('hidden');
        else shown.push(box);
    });
}

export default function FarmMap(props: Props) {
    const { t } = useTranslation();
    const container = useRef<HTMLDivElement>(null);
    const mapRef = useRef<MapLibreMap | null>(null);
    const drawRef = useRef<TerraDraw | null>(null);
    const expandRef = useRef<ExpandControl | null>(null);
    const labelsRef = useRef<maplibregl.Marker[]>([]);
    const farmPinRef = useRef<maplibregl.Marker | null>(null);
    const [ready, setReady] = useState(false);
    // The click that finishes a drawing must not also select what is under it.
    const lastFinish = useRef(0);

    // Latest callbacks and mode, read from map event handlers set up once.
    const latest = useRef(props);
    latest.current = props;

    useEffect(() => {
        if (!container.current) return;
        const { config, initialBounds, initialView, dir } = latest.current;

        const map = new maplibregl.Map({
            container: container.current,
            style: {
                version: 8,
                sources: {
                    satellite: { type: 'raster', tiles: [config.basemap.tiles], tileSize: 256, maxzoom: config.basemap.max_zoom, attribution: config.basemap.attribution },
                },
                layers: [
                    { id: 'satellite', type: 'raster', source: 'satellite' },
                ],
            },
            center: initialView ? initialView.center : config.default_center,
            zoom: initialView ? initialView.zoom : config.default_zoom,
            maxZoom: 22,
            attributionControl: { compact: true },
            locale: mapLocale(t),
        });
        mapRef.current = map;

        const expand = new ExpandControl({ expand: t('map.controls.expand'), shrink: t('map.controls.shrink') }, () => latest.current.onToggleExpanded());
        expandRef.current = expand;
        // Phones: above the scale, because the other side is full.
        const phone = window.matchMedia('(max-width: 767px)').matches;
        if (!phone) map.addControl(expand, dir === 'rtl' ? 'top-left' : 'top-right');
        map.addControl(new maplibregl.NavigationControl({ visualizePitch: false }), dir === 'rtl' ? 'top-left' : 'top-right');
        map.addControl(new maplibregl.ScaleControl({ unit: 'metric' }), dir === 'rtl' ? 'bottom-right' : 'bottom-left');
        if (phone) map.addControl(expand, dir === 'rtl' ? 'bottom-right' : 'bottom-left');
        // Phones: with the expand button, because the layer buttons reach up to the zoom buttons there.
        const start = dir === 'rtl' ? 'bottom-right' : 'bottom-left';
        map.addControl(new maplibregl.GeolocateControl({ positionOptions: { enableHighAccuracy: true } }), phone ? start : dir === 'rtl' ? 'top-left' : 'top-right');

        const hasExtent = initialBounds !== null && (initialBounds[0] !== initialBounds[2] || initialBounds[1] !== initialBounds[3]);
        if (hasExtent && initialBounds) {
            map.fitBounds(initialBounds, { padding: 40, maxZoom: 19, duration: 0 });
        } else if (!initialView && initialBounds) {
            map.fitBounds(initialBounds, { padding: 40, maxZoom: 19, duration: 0 });
        }

        map.on('load', () => {
            // Phones: the image credits start folded behind their button, off the farm.
            if (phone) {
                container.current?.querySelector('.maplibregl-ctrl-attrib')?.classList.remove('maplibregl-compact-show');
            }

            map.addSource('outline', { type: 'geojson', data: EMPTY });
            map.addSource('units', { type: 'geojson', data: EMPTY, promoteId: 'id' });
            map.addSource('plants', { type: 'geojson', data: EMPTY });
            map.addSource('weak-spots', { type: 'geojson', data: EMPTY });
            map.addSource('irrigation', { type: 'geojson', data: EMPTY, promoteId: 'id' });
            map.addSource('selection', { type: 'geojson', data: EMPTY });
            map.addSource('preview', { type: 'geojson', data: EMPTY });

            // The farm's own outline, under its areas.
            map.addLayer({
                id: 'outline-casing',
                type: 'line',
                source: 'outline',
                paint: { 'line-color': '#000000', 'line-width': 5, 'line-opacity': 0.35 },
            });
            map.addLayer({
                id: 'outline-line',
                type: 'line',
                source: 'outline',
                paint: { 'line-color': '#ffffff', 'line-width': 2.5, 'line-dasharray': ['literal', [3, 2]] },
            });
            map.addLayer({
                id: 'units-fill',
                type: 'fill',
                source: 'units',
                filter: ['==', ['geometry-type'], 'Polygon'],
                paint: { 'fill-color': ['get', 'color'], 'fill-opacity': ['case', ['boolean', ['feature-state', 'highlight'], false], ['+', 0.22, ['coalesce', ['get', 'fill_opacity'], 0.18]], ['coalesce', ['get', 'fill_opacity'], 0.18]] },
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
            // White under red, so the outline also shows on the red colours of a weak image. The fill takes the clicks.
            map.addLayer({
                id: 'weak-spots-fill',
                type: 'fill',
                source: 'weak-spots',
                paint: { 'fill-color': '#ffffff', 'fill-opacity': ['case', ['get', 'active'], 0.2, 0] },
            });
            map.addLayer({
                id: 'weak-spots-casing',
                type: 'line',
                source: 'weak-spots',
                paint: { 'line-color': '#ffffff', 'line-width': ['case', ['get', 'active'], 8, 5] },
            });
            map.addLayer({
                id: 'weak-spots-line',
                type: 'line',
                source: 'weak-spots',
                paint: { 'line-color': '#dc2626', 'line-width': ['case', ['get', 'active'], 4, 2.5] },
            });
            map.addLayer({
                id: 'irrigation-line',
                type: 'line',
                source: 'irrigation',
                filter: ['==', ['geometry-type'], 'LineString'],
                layout: { 'line-cap': 'round' },
                paint: {
                    'line-color': ['case', ['boolean', ['feature-state', 'active'], false], DRAW_COLOR, ['get', 'color']],
                    'line-width': ['case', ['boolean', ['feature-state', 'active'], false], 6, 4],
                    'line-dasharray': ['literal', [2, 1]],
                },
            });
            map.addLayer({
                id: 'irrigation-point',
                type: 'circle',
                source: 'irrigation',
                filter: ['==', ['geometry-type'], 'Point'],
                paint: {
                    'circle-color': ['get', 'color'],
                    'circle-radius': ['interpolate', ['linear'], ['zoom'], 13, 4, 17, 7, 20, 10],
                    'circle-stroke-color': ['case', ['boolean', ['feature-state', 'active'], false], DRAW_COLOR, ['==', ['get', 'condition'], 'working'], '#ffffff', '#dc2626'],
                    'circle-stroke-width': ['case', ['boolean', ['feature-state', 'active'], false], 4, 2],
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
                    new TerraDrawFreehandMode({
                        drawInteraction: 'click-move-or-drag',
                        minDistance: 10,
                        styles: { fillColor: DRAW_COLOR, outlineColor: DRAW_COLOR, closingPointColor: DRAW_COLOR, fillOpacity: 0.25, outlineWidth: 3 },
                    }),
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
            const asset = map.queryRenderedFeatures(box, { layers: ['irrigation-point', 'irrigation-line'] })[0];
            if (asset) {
                latest.current.onAssetClick(String(asset.properties.id));
                return;
            }
            const plant = map.queryRenderedFeatures(box, { layers: ['plants'] })[0];
            if (plant) {
                latest.current.onPlantClick(String(plant.properties.id));
                return;
            }
            const spot = map.queryRenderedFeatures(event.point, { layers: ['weak-spots-fill', 'weak-spots-line'] })[0];
            if (spot) {
                latest.current.onSpotClick(String(spot.properties.id));
                return;
            }
            const unit = map.queryRenderedFeatures(event.point, { layers: ['units-fill', 'units-line'] })[0];
            if (unit) latest.current.onUnitClick(String(unit.properties.id));
        };
        map.on('click', onClick);

        // Hovering a plant shows a summary box; one popup is reused.
        const hover = new maplibregl.Popup({ closeButton: false, closeOnClick: false, offset: 10, maxWidth: '260px', className: 'plant-summary-popup' });
        let hoveredId: string | null = null;
        const hideHover = () => {
            hoveredId = null;
            hover.remove();
        };

        map.on('mousemove', (event: MapMouseEvent) => {
            if (latest.current.drawMode !== 'none') {
                hideHover();
                return;
            }
            const box: [[number, number], [number, number]] = [
                [event.point.x - 4, event.point.y - 4],
                [event.point.x + 4, event.point.y + 4],
            ];
            const plant = map.queryRenderedFeatures(box, { layers: ['plants'] })[0];
            const hit = plant !== undefined || map.queryRenderedFeatures(box, { layers: ['irrigation-point', 'irrigation-line'] }).length > 0 || map.queryRenderedFeatures(event.point, { layers: ['units-fill', 'units-line'] }).length > 0;
            map.getCanvas().style.cursor = hit ? 'pointer' : '';

            if (!plant) {
                hideHover();
                return;
            }
            const properties = plant.properties as PlantFeatureProperties;
            if (hoveredId === properties.id) return;
            hoveredId = properties.id;
            const [lng, lat] = (plant.geometry as GeoJSON.Point).coordinates;
            hover.setLngLat([lng, lat]).setDOMContent(latest.current.describePlant(properties)).addTo(map);
        });
        map.on('mouseout', hideHover);
        map.on('movestart', hideHover);

        // Dragging plants ("drag" mode). Dragging a selected plant moves the whole selection.
        let drag: { start: maplibregl.LngLat; ids: Set<string>; moved: boolean } | null = null;
        const plantAt = (point: maplibregl.Point) =>
            map.queryRenderedFeatures(
                [
                    [point.x - 6, point.y - 6],
                    [point.x + 6, point.y + 6],
                ],
                { layers: ['plants'] },
            )[0];
        const shifted = (dx: number, dy: number) => {
            const all = latest.current.features?.plants.features ?? [];
            const ids = drag?.ids ?? new Set<string>();
            const features = all.map((f) => (ids.has(f.properties.id) ? { ...f, geometry: { type: 'Point' as const, coordinates: [f.geometry.coordinates[0] + dx, f.geometry.coordinates[1] + dy] } } : f));
            return features;
        };
        const startDrag = (event: MapMouseEvent | MapTouchEvent) => {
            if (latest.current.drawMode !== 'drag') return;
            const plant = plantAt(event.point);
            if (!plant) return;
            event.preventDefault();
            const id = String(plant.properties.id);
            const selected = latest.current.selectedPlantIds;
            drag = { start: event.lngLat, ids: new Set(selected.includes(id) ? selected : [id]), moved: false };
            hideHover();
            map.getCanvas().style.cursor = 'grabbing';
        };
        const moveDrag = (event: MapMouseEvent | MapTouchEvent) => {
            if (!drag) {
                if (latest.current.drawMode === 'drag') map.getCanvas().style.cursor = plantAt(event.point) ? 'grab' : '';
                return;
            }
            const dx = event.lngLat.lng - drag.start.lng;
            const dy = event.lngLat.lat - drag.start.lat;
            drag.moved = true;
            const features = shifted(dx, dy);
            (map.getSource('plants') as GeoJSONSource).setData({ type: 'FeatureCollection', features });
            const ids = drag.ids;
            (map.getSource('selection') as GeoJSONSource).setData({
                type: 'FeatureCollection',
                features: features.filter((f) => ids.has(f.properties.id) && latest.current.selectedPlantIds.includes(f.properties.id)),
            });
        };
        const endDrag = (event: MapMouseEvent | MapTouchEvent) => {
            if (!drag) return;
            const current = drag;
            drag = null;
            map.getCanvas().style.cursor = 'grab';
            if (!current.moved) return;
            const dx = event.lngLat.lng - current.start.lng;
            const dy = event.lngLat.lat - current.start.lat;
            const positions = (latest.current.features?.plants.features ?? [])
                .filter((f) => current.ids.has(f.properties.id))
                .map((f) => ({ id: f.properties.id, longitude: f.geometry.coordinates[0] + dx, latitude: f.geometry.coordinates[1] + dy }));
            latest.current.onPlantsMoved(positions);
        };
        map.on('mousedown', startDrag);
        map.on('touchstart', startDrag);
        map.on('mousemove', moveDrag);
        map.on('touchmove', moveDrag);
        map.on('mouseup', endDrag);
        map.on('touchend', endDrag);

        const reportView = () => {
            const center = map.getCenter();
            latest.current.onViewChange?.({ latitude: center.lat, longitude: center.lng, zoom: map.getZoom() });
        };
        map.on('zoomend', () => placeLabels(map, labelsRef.current));
        map.on('resize', () => placeLabels(map, labelsRef.current));
        map.on('moveend', reportView);
        map.once('load', reportView);

        return () => {
            farmPinRef.current?.remove();
            farmPinRef.current = null;
            drawRef.current?.stop();
            drawRef.current = null;
            map.remove();
            mapRef.current = null;
        };
    }, []);

    useEffect(() => expandRef.current?.show(props.expanded), [props.expanded]);

    // Constrain camera pan and zoom when the farm map is locked.
    useEffect(() => {
        const map = mapRef.current;
        if (!ready || !map) return;
        const bounds = props.lockedBounds ?? null;
        if (!bounds) {
            map.setMaxBounds(null);
            map.setMinZoom(0);
            return;
        }
        const minZoom = props.lockedMinZoom ?? 0;
        map.setMaxBounds(bounds);
        map.setMinZoom(minZoom);
        const center = map.getCenter();
        const outside = center.lng < bounds[0] || center.lng > bounds[2] || center.lat < bounds[1] || center.lat > bounds[3];
        if (outside || map.getZoom() < minZoom) {
            map.fitBounds(bounds, { padding: 32, maxZoom: 19, duration: 250 });
        }
    }, [ready, props.lockedBounds, props.lockedMinZoom]);

    // Show the farm's fixed coordinate pin until a farm outline is drawn.
    useEffect(() => {
        const map = mapRef.current;
        if (!ready || !map) return;
        const hasOutline = Boolean(props.features?.outline);
        if (!props.farmLocation || hasOutline) {
            farmPinRef.current?.remove();
            farmPinRef.current = null;
            return;
        }
        if (!farmPinRef.current) {
            farmPinRef.current = new maplibregl.Marker({ color: '#15803d' }).setLngLat([props.farmLocation.longitude, props.farmLocation.latitude]).addTo(map);
        } else {
            farmPinRef.current.setLngLat([props.farmLocation.longitude, props.farmLocation.latitude]);
        }
    }, [ready, props.farmLocation, props.features?.outline]);

    // Satellite index overlay, under the outline and the areas.
    useEffect(() => {
        const map = mapRef.current;
        if (!ready || !map) return;
        const overlay = props.overlay;
        const source = map.getSource('imagery') as maplibregl.ImageSource | undefined;
        if (!overlay) {
            if (map.getLayer('imagery')) map.removeLayer('imagery');
            if (source) map.removeSource('imagery');
            return;
        }
        const coordinates = overlay.coordinates.slice(0, 4) as [[number, number], [number, number], [number, number], [number, number]];
        if (source) {
            source.updateImage({ url: overlay.url, coordinates });
            return;
        }
        map.addSource('imagery', { type: 'image', url: overlay.url, coordinates });
        map.addLayer({ id: 'imagery', type: 'raster', source: 'imagery', paint: { 'raster-opacity': 0.85, 'raster-resampling': 'nearest', 'raster-fade-duration': 0 } }, 'outline-casing');
    }, [ready, props.overlay]);

    useEffect(() => {
        const map = mapRef.current;
        if (!ready || !map) return;
        (map.getSource('weak-spots') as GeoJSONSource).setData({
            type: 'FeatureCollection',
            features: props.weakSpots.map((s) => ({ type: 'Feature', geometry: s.geometry, properties: { id: s.id, active: s.id === props.activeSpotId } })),
        });
    }, [ready, props.weakSpots, props.activeSpotId]);

    // Data
    useEffect(() => {
        const map = mapRef.current;
        if (!ready || !map || !props.features) return;
        (map.getSource('outline') as GeoJSONSource).setData(props.features.outline ? { type: 'Feature', geometry: props.features.outline, properties: {} } : EMPTY);
        (map.getSource('units') as GeoJSONSource).setData(props.features.land_units);
        (map.getSource('plants') as GeoJSONSource).setData(props.features.plants);
        (map.getSource('irrigation') as GeoJSONSource).setData(props.features.irrigation ?? EMPTY);

        const parents = new Map(props.features.land_units.features.map((f) => [f.properties.id, f.properties.parent_id]));
        const depth = (id: string) => {
            let steps = 0;
            for (let at = parents.get(id); at && steps < 20; at = parents.get(at)) steps++;
            return steps;
        };
        labelsRef.current.forEach((marker) => marker.remove());
        labelsRef.current = props.features.land_units.features
            .filter((feature) => feature.properties.label_point && feature.properties.type !== 'row')
            .sort((a, b) => depth(a.properties.id) - depth(b.properties.id))
            .map((feature) => {
                const element = document.createElement('div');
                element.className = 'pointer-events-none rounded bg-black/55 px-1.5 py-0.5 text-xs font-medium text-white';
                element.textContent = feature.properties.map_label ?? feature.properties.name;
                return new maplibregl.Marker({ element }).setLngLat(feature.properties.label_point as [number, number]).addTo(map);
            });
        placeLabels(map, labelsRef.current);
    }, [ready, props.features]);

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

        draw.setMode(props.drawMode === 'none' || props.drawMode === 'edit' || props.drawMode === 'drag' ? 'static' : props.drawMode);
        if (props.drawMode !== 'none' && props.drawMode !== 'drag') map.getCanvas().style.cursor = 'crosshair';
    }, [ready, props.drawMode, props.editGeometry]);

    // Highlighted land units: the selected one and any related to the selected item
    const highlighted = [props.highlightUnitId, ...props.relatedUnitIds].filter((id): id is string => !!id).join(',');
    useEffect(() => {
        const map = mapRef.current;
        if (!ready || !map || !highlighted) return;
        const ids = highlighted.split(',');
        ids.forEach((id) => map.setFeatureState({ source: 'units', id }, { highlight: true }));
        return () => {
            if (map.getSource('units')) ids.forEach((id) => map.setFeatureState({ source: 'units', id }, { highlight: false }));
        };
    }, [ready, highlighted, props.features]);

    // Selected irrigation asset
    useEffect(() => {
        const map = mapRef.current;
        const id = props.activeAssetId;
        if (!ready || !map || !id) return;
        map.setFeatureState({ source: 'irrigation', id }, { active: true });
        return () => {
            if (map.getSource('irrigation')) map.setFeatureState({ source: 'irrigation', id }, { active: false });
        };
    }, [ready, props.activeAssetId, props.features]);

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
            const padding = { top: 60, bottom: 60, left: 60, right: 60 };
            if (props.focus.besidePanel) {
                const { clientWidth, clientHeight } = map.getContainer();
                // The panel is 20rem wide on a computer; on phones it covers the upper 55 % of the map.
                if (clientWidth >= 640) padding[props.dir === 'rtl' ? 'right' : 'left'] = 360;
                else Object.assign(padding, { top: clientHeight * 0.55 + 24, bottom: 24, left: 24, right: 24 });
            }
            map.fitBounds(props.focus.bounds, { padding, maxZoom: 20 });
        } else if (props.focus.center) {
            map.flyTo({ center: props.focus.center, zoom: Math.max(map.getZoom(), 19) });
        }
    }, [ready, props.focus]);

    return <div ref={container} className="h-full w-full" />;
}

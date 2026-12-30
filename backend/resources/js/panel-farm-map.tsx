import * as maplibregl from 'maplibre-gl';
import 'maplibre-gl/dist/maplibre-gl.css';
import workerUrl from 'maplibre-gl/dist/maplibre-gl-worker.mjs?url';
import { StrictMode, useCallback, useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { useTranslation } from './lib/i18n';
import { mapLocale } from './lib/mapLocale';
import { PanelContext, type PanelProps } from './lib/shared';
import type { Basemap, Bounds, Geometry } from './types/farm';

maplibregl.setWorkerUrl(workerUrl);

interface LivewireForm {
    get: (path: string) => unknown;
    set: (path: string, value: unknown, live?: boolean) => void;
    $watch?: (path: string, cb: (value: unknown) => void) => void;
}

interface PickerConfig {
    basemap: Basemap;
    default_center: [number, number];
    default_zoom: number;
    default_farm_zoom: number;
    geocode_url: string;
    can_edit: boolean;
    locale: 'ar' | 'en';
    dir: 'rtl' | 'ltr';
    initial: {
        latitude: number | null;
        longitude: number | null;
        map_zoom: number;
        map_locked: boolean;
        outline: Geometry | null;
        lock_bounds: Bounds | null;
        lock_min_zoom: number | null;
    };
    translations: PanelProps['translations'];
}

interface GeocodeResult {
    label: string;
    latitude: number;
    longitude: number;
    bounds: Bounds | null;
}

function toCoord(value: unknown, min: number, max: number): number | null {
    if (value === null || value === undefined || value === '') return null;
    const parsed = Number(value);
    if (!Number.isFinite(parsed) || parsed < min || parsed > max) return null;
    return parsed;
}

function computePointLockBounds(lng: number, lat: number, zoom: number): Bounds {
    const halfLat = Math.min(0.5, Math.max(0.0015, 180 / 2 ** Math.max(1, zoom - 1)));
    const halfLng = halfLat / Math.max(0.2, Math.cos((lat * Math.PI) / 180));
    return [
        Math.max(-180, Number((lng - halfLng).toFixed(6))),
        Math.max(-85, Number((lat - halfLat).toFixed(6))),
        Math.min(180, Number((lng + halfLng).toFixed(6))),
        Math.min(85, Number((lat + halfLat).toFixed(6))),
    ];
}

function computeMinZoom(bounds: Bounds): number {
    const spanLng = Math.max(0.0005, bounds[2] - bounds[0]);
    return Math.max(6, Math.min(17, Math.floor(Math.log2(360 / spanLng))));
}

function geometryBounds(geometry: Geometry): Bounds | null {
    const coords: number[][] = [];
    const walk = (value: unknown) => {
        if (Array.isArray(value) && typeof value[0] === 'number') coords.push(value as number[]);
        else if (Array.isArray(value)) value.forEach(walk);
    };
    if ('coordinates' in geometry) walk(geometry.coordinates);
    if (coords.length === 0) return null;
    const xs = coords.map((c) => c[0]);
    const ys = coords.map((c) => c[1]);
    return [Math.min(...xs), Math.min(...ys), Math.max(...xs), Math.max(...ys)];
}

function FarmLocationPicker({ config, wire }: { config: PickerConfig; wire: LivewireForm | undefined }) {
    const { t } = useTranslation();
    const containerRef = useRef<HTMLDivElement>(null);
    const mapRef = useRef<maplibregl.Map | null>(null);
    const markerRef = useRef<maplibregl.Marker | null>(null);
    const [ready, setReady] = useState(false);

    const [lat, setLat] = useState<number | null>(config.initial.latitude);
    const [lng, setLng] = useState<number | null>(config.initial.longitude);
    const [zoom, setZoom] = useState<number>(config.initial.map_zoom || config.default_farm_zoom);
    const [locked, setLocked] = useState<boolean>(config.initial.map_locked);
    const [query, setQuery] = useState('');
    const [results, setResults] = useState<GeocodeResult[]>([]);
    const [searching, setSearching] = useState(false);
    const [statusMessage, setStatusMessage] = useState<string | null>(null);

    const stateRef = useRef({ lat, lng, zoom, locked, canEdit: config.can_edit });
    stateRef.current = { lat, lng, zoom, locked, canEdit: config.can_edit };

    const syncToWire = useCallback(
        (nextLat: number | null, nextLng: number | null, nextZoom?: number) => {
            if (!wire || !config.can_edit) return;
            wire.set('data.latitude', nextLat !== null ? Number(nextLat.toFixed(6)) : null, false);
            wire.set('data.longitude', nextLng !== null ? Number(nextLng.toFixed(6)) : null, false);
            if (nextZoom !== undefined) {
                wire.set('data.map_zoom', Math.max(6, Math.min(20, Math.round(nextZoom))), false);
            }
        },
        [wire, config.can_edit],
    );

    const placePin = useCallback(
        (nextLat: number, nextLng: number, nextZoom?: number, fly = false) => {
            const roundedLat = Number(nextLat.toFixed(6));
            const roundedLng = Number(nextLng.toFixed(6));
            const targetZoom = nextZoom ?? stateRef.current.zoom ?? config.default_farm_zoom;
            setLat(roundedLat);
            setLng(roundedLng);
            setZoom(targetZoom);
            setStatusMessage(null);
            syncToWire(roundedLat, roundedLng, targetZoom);
            if (fly && mapRef.current) {
                mapRef.current.flyTo({ center: [roundedLng, roundedLat], zoom: Math.max(targetZoom, 15), duration: 500 });
            }
        },
        [config.default_farm_zoom, syncToWire],
    );

    // Watch Filament form inputs (latitude, longitude, map_locked) for changes.
    useEffect(() => {
        if (!wire?.$watch) return;
        wire.$watch('data.latitude', (value) => {
            const parsed = toCoord(value, -90, 90);
            setLat((prev) => (prev === parsed ? prev : parsed));
        });
        wire.$watch('data.longitude', (value) => {
            const parsed = toCoord(value, -180, 180);
            setLng((prev) => (prev === parsed ? prev : parsed));
        });
        wire.$watch('data.map_locked', (value) => {
            setLocked(Boolean(value));
        });
    }, [wire]);

    // Initialize MapLibre satellite map once.
    useEffect(() => {
        if (!containerRef.current) return;

        const hasCoords = config.initial.latitude !== null && config.initial.longitude !== null;
        const map = new maplibregl.Map({
            container: containerRef.current,
            style: {
                version: 8,
                sources: {
                    satellite: {
                        type: 'raster',
                        tiles: [config.basemap.tiles],
                        tileSize: 256,
                        maxzoom: config.basemap.max_zoom,
                        attribution: config.basemap.attribution,
                    },
                },
                layers: [{ id: 'satellite', type: 'raster', source: 'satellite' }],
            },
            center: hasCoords ? [config.initial.longitude as number, config.initial.latitude as number] : config.default_center,
            zoom: hasCoords ? config.initial.map_zoom || config.default_farm_zoom : config.default_zoom,
            maxZoom: 21,
            attributionControl: { compact: true },
            locale: mapLocale(t),
        });
        mapRef.current = map;

        map.addControl(new maplibregl.NavigationControl({ visualizePitch: false }), config.dir === 'rtl' ? 'top-left' : 'top-right');
        map.addControl(new maplibregl.ScaleControl({ unit: 'metric' }), config.dir === 'rtl' ? 'bottom-right' : 'bottom-left');

        const outlineBounds = config.initial.outline ? geometryBounds(config.initial.outline) : null;
        if (!hasCoords && outlineBounds) {
            map.fitBounds(outlineBounds, { padding: 36, maxZoom: 19, duration: 0 });
        }

        map.on('load', () => {
            if (config.initial.outline) {
                map.addSource('farm-outline', {
                    type: 'geojson',
                    data: { type: 'Feature', geometry: config.initial.outline as GeoJSON.Geometry, properties: {} },
                });
                map.addLayer({
                    id: 'farm-outline-casing',
                    type: 'line',
                    source: 'farm-outline',
                    paint: { 'line-color': '#000000', 'line-width': 5, 'line-opacity': 0.35 },
                });
                map.addLayer({
                    id: 'farm-outline-line',
                    type: 'line',
                    source: 'farm-outline',
                    paint: { 'line-color': '#ffffff', 'line-width': 2.5, 'line-dasharray': ['literal', [3, 2]] },
                });
            }
            setReady(true);
        });

        map.on('click', (event) => {
            const { locked: isLocked, canEdit } = stateRef.current;
            if (!canEdit || isLocked) return;
            const currentZoom = Math.max(15, Math.min(20, Math.round(map.getZoom())));
            placePin(event.lngLat.lat, event.lngLat.lng, currentZoom, false);
        });

        map.on('zoomend', () => {
            const { locked: isLocked, canEdit } = stateRef.current;
            if (!canEdit || isLocked) return;
            const currentZoom = Math.max(6, Math.min(20, Math.round(map.getZoom())));
            setZoom(currentZoom);
            if (wire) wire.set('data.map_zoom', currentZoom, false);
        });

        return () => {
            markerRef.current?.remove();
            markerRef.current = null;
            map.remove();
            mapRef.current = null;
        };
    }, []);

    // Keep pin marker synced with latitude/longitude and lock state.
    useEffect(() => {
        const map = mapRef.current;
        if (!ready || !map) return;

        if (lat === null || lng === null) {
            markerRef.current?.remove();
            markerRef.current = null;
            return;
        }

        const draggable = config.can_edit && !locked;
        if (!markerRef.current) {
            const marker = new maplibregl.Marker({ color: '#15803d', draggable }).setLngLat([lng, lat]).addTo(map);
            marker.on('dragend', () => {
                const pos = marker.getLngLat();
                const currentZoom = Math.max(6, Math.min(20, Math.round(map.getZoom())));
                placePin(pos.lat, pos.lng, currentZoom, false);
            });
            markerRef.current = marker;
        } else {
            markerRef.current.setLngLat([lng, lat]);
            markerRef.current.setDraggable(draggable);
        }

        const center = map.getCenter();
        if (Math.abs(center.lat - lat) > 0.0005 || Math.abs(center.lng - lng) > 0.0005) {
            map.easeTo({ center: [lng, lat], zoom: Math.max(map.getZoom(), zoom || config.default_farm_zoom), duration: 400 });
        }
    }, [ready, lat, lng, locked, zoom, config.can_edit, config.default_farm_zoom, placePin]);

    // Apply or clear map viewport lock constraints on the preview.
    useEffect(() => {
        const map = mapRef.current;
        if (!ready || !map) return;

        if (!locked) {
            map.setMaxBounds(null);
            map.setMinZoom(0);
            return;
        }

        let lockBounds: Bounds | null = null;
        if (lat !== null && lng !== null) {
            lockBounds = computePointLockBounds(lng, lat, zoom || config.default_farm_zoom);
        } else if (config.initial.lock_bounds) {
            lockBounds = config.initial.lock_bounds;
        } else if (config.initial.outline) {
            const ob = geometryBounds(config.initial.outline);
            if (ob) {
                const padLng = Math.max((ob[2] - ob[0]) * 0.25, 0.0015);
                const padLat = Math.max((ob[3] - ob[1]) * 0.25, 0.0015);
                lockBounds = [Math.max(-180, ob[0] - padLng), Math.max(-85, ob[1] - padLat), Math.min(180, ob[2] + padLng), Math.min(85, ob[3] + padLat)];
            }
        }

        if (!lockBounds) return;
        const minZoom = computeMinZoom(lockBounds);
        map.setMaxBounds(lockBounds);
        map.setMinZoom(minZoom);
        if (map.getZoom() < minZoom) {
            map.fitBounds(lockBounds, { padding: 24, maxZoom: zoom || config.default_farm_zoom, duration: 300 });
        }
    }, [ready, locked, lat, lng, zoom, config.default_farm_zoom, config.initial.lock_bounds, config.initial.outline]);

    const runGeocode = async (searchText: string) => {
        const q = searchText.trim();
        if (q.length < 2) {
            setStatusMessage(t('map.location_picker.empty_address'));
            return;
        }
        setSearching(true);
        setStatusMessage(null);
        setResults([]);
        try {
            const response = await fetch(`${config.geocode_url}?q=${encodeURIComponent(q)}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            if (!response.ok) {
                setStatusMessage(t('map.location_picker.search_failed'));
                return;
            }
            const payload = (await response.json()) as { results?: GeocodeResult[] };
            const found = payload.results ?? [];
            if (found.length === 0) {
                setStatusMessage(t('map.location_picker.no_results'));
                return;
            }
            setResults(found);
            if (found.length === 1) {
                placePin(found[0].latitude, found[0].longitude, config.default_farm_zoom, true);
                setResults([]);
            }
        } catch {
            setStatusMessage(t('map.location_picker.search_failed'));
        } finally {
            setSearching(false);
        }
    };

    const locateFromFormAddress = () => {
        const parts = [wire?.get('data.address'), wire?.get('data.district'), wire?.get('data.governorate')]
            .map((v) => (typeof v === 'string' ? v.trim() : ''))
            .filter(Boolean);
        const combined = parts.join(', ');
        if (!combined) {
            setStatusMessage(t('map.location_picker.empty_address'));
            return;
        }
        setQuery(combined);
        void runGeocode(combined);
    };

    const clearLocation = () => {
        if (!config.can_edit || locked) return;
        setLat(null);
        setLng(null);
        setResults([]);
        setStatusMessage(null);
        syncToWire(null, null);
    };

    const editable = config.can_edit && !locked;

    return (
        <div className="space-y-2.5" dir={config.dir}>
            {config.can_edit && (
                <div className="flex flex-wrap items-center gap-2">
                    <div className="flex min-w-[220px] flex-1 items-center gap-1.5">
                        <input
                            type="text"
                            value={query}
                            disabled={!editable || searching}
                            onChange={(e) => setQuery(e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter') {
                                    e.preventDefault();
                                    void runGeocode(query);
                                }
                            }}
                            placeholder={t('map.location_picker.search_placeholder')}
                            className="w-full rounded-lg border border-stone-300 bg-white px-3 py-1.5 text-sm text-stone-900 shadow-xs focus:border-green-700 focus:outline-none disabled:cursor-not-allowed disabled:opacity-60"
                        />
                        <button
                            type="button"
                            disabled={!editable || searching}
                            onClick={() => void runGeocode(query)}
                            className="shrink-0 rounded-lg bg-green-700 px-3 py-1.5 text-sm font-medium text-white shadow-xs hover:bg-green-800 disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            {searching ? t('map.location_picker.searching') : t('map.location_picker.search')}
                        </button>
                    </div>
                    <button
                        type="button"
                        disabled={!editable || searching}
                        onClick={locateFromFormAddress}
                        className="rounded-lg border border-stone-300 bg-white px-3 py-1.5 text-sm font-medium text-stone-700 shadow-xs hover:bg-stone-50 disabled:cursor-not-allowed disabled:opacity-60"
                    >
                        {t('map.location_picker.use_address')}
                    </button>
                    {editable && lat !== null && lng !== null && (
                        <button
                            type="button"
                            onClick={clearLocation}
                            className="rounded-lg border border-stone-300 bg-white px-2.5 py-1.5 text-xs font-medium text-stone-600 hover:bg-stone-50"
                        >
                            {t('map.location_picker.clear')}
                        </button>
                    )}
                </div>
            )}

            {results.length > 0 && editable && (
                <ul className="divide-y divide-stone-200 overflow-hidden rounded-lg border border-stone-200 bg-white text-sm shadow-xs">
                    {results.map((item, idx) => (
                        <li key={`${item.latitude}-${item.longitude}-${idx}`}>
                            <button
                                type="button"
                                onClick={() => {
                                    placePin(item.latitude, item.longitude, config.default_farm_zoom, true);
                                    setResults([]);
                                }}
                                className="flex w-full items-center justify-between gap-3 px-3 py-2 text-start hover:bg-stone-50"
                            >
                                <span className="truncate text-stone-800">{item.label}</span>
                                <span className="shrink-0 text-xs text-stone-500" dir="ltr">
                                    {item.latitude.toFixed(5)}, {item.longitude.toFixed(5)}
                                </span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}

            {statusMessage && <p className="text-xs text-amber-700">{statusMessage}</p>}

            <div className="relative overflow-hidden rounded-lg border border-stone-300">
                <div ref={containerRef} role="region" aria-label={t('map.location_picker.label')} dir="ltr" className="h-80 w-full" />
                {locked && (
                    <div className="pointer-events-none absolute start-3 top-3 z-10 inline-flex items-center gap-1.5 rounded-md bg-stone-900/80 px-2.5 py-1 text-xs font-medium text-white shadow">
                        <svg viewBox="0 0 20 20" fill="currentColor" className="h-3.5 w-3.5" aria-hidden="true">
                            <path
                                fillRule="evenodd"
                                d="M10 1a4.5 4.5 0 0 0-4.5 4.5V9H5a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-6a2 2 0 0 0-2-2h-.5V5.5A4.5 4.5 0 0 0 10 1Zm3 8V5.5a3 3 0 1 0-6 0V9h6Z"
                                clipRule="evenodd"
                            />
                        </svg>
                        <span>{t('map.lock.locked_badge')}</span>
                    </div>
                )}
            </div>

            <p className="text-xs text-stone-500">
                {!config.can_edit
                    ? t('map.location_picker.readonly_hint')
                    : locked
                      ? t('map.location_picker.locked_hint')
                      : t('map.location_picker.hint')}
            </p>
        </div>
    );
}

function mountAll(): void {
    const livewire = (window as unknown as { Livewire?: { find: (id: string) => LivewireForm | undefined } }).Livewire;
    document.querySelectorAll<HTMLElement>('[data-farm-location-map]').forEach((box) => {
        if (box.dataset.mounted === '1') return;
        const raw = box.dataset.farmLocationMap;
        if (!raw) return;
        box.dataset.mounted = '1';
        const config = JSON.parse(raw) as PickerConfig;
        const wireId = box.closest('[wire\\:id]')?.getAttribute('wire:id');
        const wire = wireId ? livewire?.find(wireId) : undefined;
        const shared: PanelProps = {
            locale: config.locale,
            dir: config.dir,
            translations: config.translations,
            areaColors: {},
        };
        createRoot(box).render(
            <StrictMode>
                <PanelContext value={shared}>
                    <FarmLocationPicker config={config} wire={wire} />
                </PanelContext>
            </StrictMode>,
        );
    });
}

document.addEventListener('livewire:initialized', mountAll);
document.addEventListener('livewire:navigated', mountAll);
if (document.readyState !== 'loading' && (window as unknown as { Livewire?: unknown }).Livewire) {
    mountAll();
}

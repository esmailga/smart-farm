import { Link, router, usePage } from '@inertiajs/react';
import { useCallback, useEffect, useMemo, useRef, useState, type CSSProperties } from 'react';
import AreaIcon from '../../Components/AreaIcon';
import FarmSideNav from '../../Components/FarmSideNav';
import FarmMap, { type DrawMode, type MapFocus } from '../../Components/map/FarmMap';
import { CompactCropPicker, EMPTY_CROP } from '../../Components/CropFields';
import GridDialog from '../../Components/map/GridDialog';
import FertilizerDialog from '../../Components/map/FertilizerDialog';
import WateringDialog from '../../Components/map/WateringDialog';
import TaskForm from '../../Components/map/TaskForm';
import TaskList from '../../Components/map/TaskList';
import HarvestDialog from '../../Components/map/HarvestDialog';
import FruitCountDialog from '../../Components/map/FruitCountDialog';
import DesuckerDialog from '../../Components/plant/DesuckerDialog';
import TestLayerPanel from '../../Components/map/TestLayerPanel';
import HealthLayerPanel from '../../Components/map/HealthLayerPanel';
import ImageryLayerPanel from '../../Components/imagery/ImageryLayerPanel';
import { useWeakSpots } from '../../Components/imagery/useWeakSpots';
import type { ImageryLayer, VegetationIndex } from '../../Components/imagery/types';
import ImportDialog from '../../Components/map/ImportDialog';
import IrrigationAssetForm from '../../Components/map/IrrigationAssetForm';
import LandUnitForm from '../../Components/map/LandUnitForm';
import LandUnitTree from '../../Components/map/LandUnitTree';
import PlantDetails from '../../Components/map/PlantDetails';
import PlantForm from '../../Components/map/PlantForm';
import { plantSummary } from '../../Components/map/plantSummary';
import SelectionBar from '../../Components/map/SelectionBar';
import StageDialog, { stageResultText } from '../../Components/map/StageDialog';
import RequestVisitButton, { type VisitRequestConfig } from '../../Components/visits/RequestVisitButton';
import { Alert, Button } from '../../Components/ui';
import AppLayout from '../../Layouts/AppLayout';
import { formatDate, formatNumber } from '../../lib/format';
import { HttpError, http } from '../../lib/http';
import { useTranslation } from '../../lib/i18n';
import { formatArea, formatLength } from '../../lib/measure';
import { smoothCorners } from '../../lib/smooth';
import type { SharedProps } from '../../types';
import type { Bounds, CropSelection, Geometry, HealthLayer, IrrigationAsset, LandUnit, MapConfig, MapFeatures, MapOptions, MapTask, Plant, PlantFeatureProperties, TestLayer, TreeNode } from '../../types/farm';

interface Props {
    farm: { id: string; name: string; code: string | null; organization: string; area_m2: number | null; location: { latitude: number; longitude: number } | null; map_locked: boolean; map_zoom: number | null };
    landUnits: LandUnit[];
    tree: TreeNode[];
    irrigationAssets: IrrigationAsset[];
    bounds: Bounds | null;
    options: MapOptions;
    map: MapConfig;
    plantUsage: { limit: number | null; used: number };
    tasks: MapTask[];
    visit_request: VisitRequestConfig | null;
    can: { edit: boolean; lock_map: boolean; harvest: boolean; report: boolean; cases: boolean; stages: boolean; fertilizer: boolean; irrigation: boolean; tasks_manage: boolean; tasks_own: boolean; fruit: boolean; stems: boolean };
    urls: Record<'tasks' | 'features' | 'land_units' | 'land_units_import' | 'plants' | 'plants_select' | 'plants_bulk' | 'desuckerings' | 'plants_move' | 'grid' | 'import' | 'import_template' | 'labels' | 'farms' | 'harvests' | 'cases' | 'irrigation_assets' | 'stage_observations' | 'fertilizer_applications' | 'waterings' | 'health_layer' | 'fruit_counts' | 'outline' | 'outline_import' | 'map_lock', string> & { harvests_page: string | null; weather: string | null; warehouses_manage: string | null; fruit: string | null; imagery: string | null; imagery_layer: string | null; tests_layer: string | null };
}

/** The panel's parts on a phone, where only one fits at a time. */
type Tab = 'tasks' | 'areas' | 'tools';

/** How much of a phone's screen the panel takes. */
type Sheet = 'low' | 'half' | 'full';
const SHEET: Record<Sheet, string> = { low: 'max-md:h-12', half: 'max-md:h-[45%]', full: 'max-md:h-[88%]' };

/** What the next click on the map is for. */
type Task =
    | { kind: 'browse' }
    | { kind: 'draw-unit'; shape: 'polygon' | 'linestring'; parentId: string | null }
    | { kind: 'draw-shape'; unitId: string; shape: 'polygon' | 'linestring' }
    | { kind: 'edit-shape'; unitId: string }
    | { kind: 'add-plants' }
    | { kind: 'move-plant'; plantId: string }
    | { kind: 'grid-area' }
    | { kind: 'select' }
    | { kind: 'move-plants' }
    | { kind: 'draw-asset'; type: string }
    | { kind: 'redraw-asset'; assetId: string; type: string }
    | { kind: 'draw-outline' }
    | { kind: 'edit-outline' };

/** Tasks that draw an area, which can be drawn point by point or freehand. */
const AREA_TASKS: Task['kind'][] = ['draw-unit', 'draw-shape', 'grid-area', 'select', 'draw-outline'];

/** Degrees shown around a weak spot (about 80 m). */
const SPOT_MARGIN = 0.0007;

function geometryBounds(geometry: Geometry): Bounds {
    const coords: number[][] = [];
    const walk = (value: unknown) => {
        if (Array.isArray(value) && typeof value[0] === 'number') coords.push(value as number[]);
        else if (Array.isArray(value)) value.forEach(walk);
    };
    walk((geometry as { coordinates: unknown }).coordinates);
    const xs = coords.map((c) => c[0]);
    const ys = coords.map((c) => c[1]);
    return [Math.min(...xs), Math.min(...ys), Math.max(...xs), Math.max(...ys)];
}

function insideRing(point: number[], ring: number[][]): boolean {
    let inside = false;
    for (let i = 0, j = ring.length - 1; i < ring.length; j = i++) {
        const [xi, yi] = ring[i];
        const [xj, yj] = ring[j];
        if (yi > point[1] !== yj > point[1] && point[0] < ((xj - xi) * (point[1] - yi)) / (yj - yi) + xi) inside = !inside;
    }
    return inside;
}

/** The crop chosen for a whole area, to start a harvest or a growth stage from. */
function unitCrop(unit: LandUnit): CropSelection | null {
    return unit.crop_id ? { crop_id: unit.crop_id, crop_variety_id: unit.crop_variety_id, rootstock_id: null } : null;
}

/** The smallest drawn area around a point: the default "inside" for a newly drawn area. */
function containingUnitId(point: number[], features: MapFeatures | null, excludeId?: string): string | null {
    let best: { id: string; size: number } | null = null;
    for (const feature of features?.land_units.features ?? []) {
        if (feature.properties.id === excludeId) continue;
        const polygons = feature.geometry.type === 'Polygon' ? [feature.geometry.coordinates] : feature.geometry.type === 'MultiPolygon' ? feature.geometry.coordinates : [];
        for (const rings of polygons) {
            if (insideRing(point, rings[0]) && !rings.slice(1).some((hole) => insideRing(point, hole))) {
                const [w, s, e, n] = geometryBounds(feature.geometry);
                const size = (e - w) * (n - s);
                if (!best || size < best.size) best = { id: feature.properties.id, size };
            }
        }
    }
    return best?.id ?? null;
}

export default function FarmMapPage({ farm, landUnits, tree, irrigationAssets, bounds, options, map, plantUsage, tasks: initialTasks, visit_request, can, urls }: Props) {
    const { t, locale, dir } = useTranslation();
    const [features, setFeatures] = useState<MapFeatures | null>(null);
    const [loadError, setLoadError] = useState(false);
    const [task, setTask] = useState<Task>({ kind: 'browse' });
    const [focus, setFocus] = useState<MapFocus | null>(null);
    const [selectedUnitId, setSelectedUnitId] = useState<string | null>(null);
    const [activePlant, setActivePlant] = useState<Plant | null>(null);
    const [editingPlant, setEditingPlant] = useState(false);
    const [selectedIds, setSelectedIds] = useState<string[]>([]);
    // Crop given to each plant added by clicking on the map.
    const [newPlantCrop, setNewPlantCrop] = useState<CropSelection>(EMPTY_CROP);
    const [fertilizer, setFertilizer] = useState<{ landUnitId: string | null; lineId?: string | null; taskId?: string } | null>(null);
    const [watering, setWatering] = useState<{ landUnitId: string | null; taskId?: string } | null>(null);
    const [tasks, setTasks] = useState<MapTask[]>(initialTasks);
    const [taskForm, setTaskForm] = useState<{ landUnitId: string | null } | null>(null);
    const [taskBusy, setTaskBusy] = useState<string | null>(null);
    useEffect(() => setTasks(initialTasks), [initialTasks]);
    const { areaColors, farmNav } = usePage<SharedProps>().props;
    const areaStyle = (area: string) => ({ '--area': areaColors[area] }) as CSSProperties;
    const hasTools = can.edit || can.fertilizer || can.irrigation;
    const tabs: Tab[] = [...(initialTasks.length > 0 || can.tasks_manage || can.tasks_own ? (['tasks'] as const) : []), 'areas', ...(hasTools ? (['tools'] as const) : [])];
    const [tab, setTab] = useState<Tab>(tabs[0]);
    const openedTask = useRef<string | null>(null);
    const [sheet, setSheet] = useState<Sheet>('half');
    /** The map covers the whole page: no menus, and the panel only shows when something on the map is open. */
    const [expanded, setExpanded] = useState(false);
    const [fruitCount, setFruitCount] = useState<{ plantId: string; tag: string } | { landUnitId: string; name: string } | null>(null);
    const [desucker, setDesucker] = useState<string[] | null>(null);
    const [harvest, setHarvest] = useState<{ source: { plantIds: string[] } | { landUnitId: string; name: string }; crop: CropSelection | null } | null>(null);
    const [unitForm, setUnitForm] = useState<{ unit: LandUnit | null; geometry: Geometry | null; parentId: string | null } | null>(null);
    const [grid, setGrid] = useState<{ unit: LandUnit | null; geometry: Geometry | null } | null>(null);
    const [importOpen, setImportOpen] = useState(false);
    const [preview, setPreview] = useState<[number, number][] | null>(null);
    const [editedShape, setEditedShape] = useState<Geometry | null>(null);
    // A changed shape loaded back into the editor (e.g. after Smooth corners).
    const [shapeDraft, setShapeDraft] = useState<Geometry | null>(null);
    const [freehand, setFreehand] = useState(false);
    const [confirmDelete, setConfirmDelete] = useState<'unit' | 'plant' | 'asset' | null>(null);
    /** Open tasks that deleting the chosen area cancels; null until the server has counted them. */
    const [cancelledTasks, setCancelledTasks] = useState<number | null>(null);
    const [stage, setStage] = useState<{ source: { plantIds: string[] } | { landUnitId: string; name: string }; crop: CropSelection | null } | null>(null);
    const [activeAssetId, setActiveAssetId] = useState<string | null>(null);
    const [assetForm, setAssetForm] = useState<{ asset: IrrigationAsset | null; type: string; geometry: Geometry | null } | null>(null);
    const [notice, setNotice] = useState<{ tone: 'success' | 'error' | 'info'; text: string } | null>(null);
    const [mapLocked, setMapLocked] = useState(farm.map_locked);
    const [farmLocation, setFarmLocation] = useState(farm.location);
    const [lockBounds, setLockBounds] = useState<Bounds | null>(map.lock_bounds ?? null);
    const [lockMinZoom, setLockMinZoom] = useState<number | null>(map.lock_min_zoom ?? null);
    const [lockBusy, setLockBusy] = useState(false);
    const currentViewRef = useRef<{ latitude: number; longitude: number; zoom: number } | null>(null);
    useEffect(() => {
        setMapLocked(farm.map_locked);
        setFarmLocation(farm.location);
        setLockBounds(map.lock_bounds ?? null);
        setLockMinZoom(map.lock_min_zoom ?? null);
    }, [farm.map_locked, farm.location, map.lock_bounds, map.lock_min_zoom]);

    const unitsById = useMemo(() => Object.fromEntries(landUnits.map((u) => [u.id, u])), [landUnits]);
    const cropsById = useMemo(() => Object.fromEntries(options.crops.map((c) => [c.id, c])), [options.crops]);
    /** Leaf crops (qat) are harvested by cuts, not counted. */
    const countable = (cropId: string | null) => !!cropId && cropsById[cropId]?.harvest_part !== 'leaf';
    /** The crop (and variety) the chosen plants share, if they share one. */
    const sharedCrop = (ids: string[]): CropSelection | null => {
        const wanted = new Set(ids);
        const found = new Set<string>();
        const varieties = new Set<string>();
        for (const f of features?.plants.features ?? []) {
            if (!wanted.has(f.properties.id)) continue;
            found.add(f.properties.crop ?? '');
            varieties.add(f.properties.variety ?? '');
        }
        const [crop] = [...found];
        if (found.size !== 1 || !crop) return null;
        const [variety] = [...varieties];
        return { crop_id: crop, crop_variety_id: varieties.size === 1 && variety ? variety : null, rootstock_id: null };
    };
    /** Banana mats among the chosen plants (they carry stems). */
    const matCount = (ids: string[]): number => {
        const wanted = new Set(ids);
        return (features?.plants.features ?? []).filter((f) => wanted.has(f.properties.id) && f.properties.stems != null).length;
    };
    const activeAsset = activeAssetId ? (irrigationAssets.find((a) => a.id === activeAssetId) ?? null) : null;
    const assetType = (type: string) => options.irrigation_types.find((o) => o.value === type) ?? options.irrigation_types[0];
    const assetShape = (type: string): 'point' | 'linestring' => (assetType(type).shape === 'LineString' ? 'linestring' : 'point');
    const selectedUnit = selectedUnitId ? (unitsById[selectedUnitId] ?? null) : null;
    const describePlant = useCallback(
        (plant: PlantFeatureProperties) =>
            plantSummary(plant, { t, locale, statuses: options.plant_statuses, crops: cropsById, unitName: (id) => (id ? (unitsById[id]?.name ?? null) : null) }),
        [t, locale, options.plant_statuses, cropsById, unitsById],
    );
    const unitGeometry = useCallback((id: string) => features?.land_units.features.find((f) => f.properties.id === id)?.geometry ?? null, [features]);

    const loadFeatures = useCallback(async () => {
        try {
            setFeatures(await http.get<MapFeatures>(urls.features));
            setLoadError(false);
        } catch {
            setLoadError(true);
        }
    }, [urls.features]);

    useEffect(() => {
        loadFeatures();
    }, [loadFeatures]);

    // Plant health layer: plants coloured by their case's severity, filtered by disease.
    const [healthOn, setHealthOn] = useState(false);
    const [health, setHealth] = useState<HealthLayer | null>(null);
    const [healthLoading, setHealthLoading] = useState(false);
    const [healthClosed, setHealthClosed] = useState(false);
    const [hiddenConditions, setHiddenConditions] = useState<string[]>([]);
    useEffect(() => {
        if (!healthOn) return;
        let current = true;
        setHealthLoading(true);
        http.get<HealthLayer>(`${urls.health_layer}?closed=${healthClosed ? 1 : 0}`)
            .then((layer) => current && setHealth(layer))
            .catch(() => current && setNotice({ tone: 'error', text: t('common.error') }))
            .finally(() => current && setHealthLoading(false));
        return () => {
            current = false;
        };
    }, [healthOn, healthClosed, urls.health_layer, t]);

    // Satellite imagery layer: a vegetation index image of one date over the farm.
    const [imageryOn, setImageryOn] = useState(false);
    const [imagery, setImagery] = useState<ImageryLayer | null>(null);
    const [imageryLoading, setImageryLoading] = useState(false);
    const [imageryIndex, setImageryIndex] = useState<VegetationIndex>('ndvi');
    const [imagerySceneId, setImagerySceneId] = useState<string | null>(null);
    useEffect(() => {
        if (!imageryOn || imagery || !urls.imagery_layer) return;
        let current = true;
        setImageryLoading(true);
        http.get<ImageryLayer>(urls.imagery_layer)
            .then((layer) => {
                if (!current) return;
                setImagery(layer);
                setImagerySceneId(layer.scenes[0]?.id ?? null);
            })
            .catch(() => current && setNotice({ tone: 'error', text: t('common.error') }))
            .finally(() => current && setImageryLoading(false));
        return () => {
            current = false;
        };
    }, [imageryOn, imagery, urls.imagery_layer, t]);
    const imageryScene = useMemo(() => {
        if (!imageryOn || !imagery) return null;
        const withIndex = imagery.scenes.filter((s) => s.overlays[imageryIndex]);
        return withIndex.find((s) => s.id === imagerySceneId) ?? withIndex[0] ?? null;
    }, [imageryOn, imagery, imageryIndex, imagerySceneId]);
    const imageryOverlay = imageryScene?.overlays[imageryIndex] ?? null;
    const [weakSpotsOn, setWeakSpotsOn] = useState(true);
    const weakSpots = useWeakSpots(weakSpotsOn, imageryScene?.weak_spots_url, imageryIndex);
    const [activeSpotId, setActiveSpotId] = useState<string | null>(null);
    const openWeakSpot = (id: string) => {
        const spot = weakSpots.spots.find((s) => s.id === id);
        if (!spot) return;
        setActiveSpotId(id);
        // With some of the area around it: a spot can be only 20 m wide.
        const [w, s, e, n] = geometryBounds(spot.geometry);
        setFocus({ key: Date.now(), bounds: [w - SPOT_MARGIN, s - SPOT_MARGIN, e + SPOT_MARGIN, n + SPOT_MARGIN], besidePanel: true });
    };

    // Soil and leaf tests layer: areas coloured by the latest number of one measurement.
    const [testsOn, setTestsOn] = useState(false);
    const [tests, setTests] = useState<TestLayer | null>(null);
    const [testsLoading, setTestsLoading] = useState(false);
    const [testsKey, setTestsKey] = useState<string | null>(null);
    useEffect(() => {
        if (!testsOn || tests || !urls.tests_layer) return;
        let current = true;
        setTestsLoading(true);
        http.get<TestLayer>(urls.tests_layer)
            .then((layer) => current && setTests(layer))
            .catch(() => current && setNotice({ tone: 'error', text: t('common.error') }))
            .finally(() => current && setTestsLoading(false));
        return () => {
            current = false;
        };
    }, [testsOn, tests, urls.tests_layer, t]);
    const measurement = tests?.measurements.find((m) => m.key === testsKey) ?? tests?.measurements[0] ?? null;

    const mapFeatures = useMemo<MapFeatures | null>(() => {
        if (features && testsOn && tests) {
            const readings = new Map(measurement?.areas.map((a) => [a.id, a]));
            const none = tests.levels.find((l) => l.value === 'none')?.color ?? '#a8a29e';
            return {
                ...features,
                land_units: {
                    ...features.land_units,
                    features: features.land_units.features.map((f) => {
                        const reading = readings.get(f.properties.id);
                        return {
                            ...f,
                            properties: {
                                ...f.properties,
                                color: reading?.color ?? none,
                                // An area inside another one is drawn over it: its own number covers the outer colour, a borrowed one adds none.
                                fill_opacity: !reading ? 0.1 : !f.properties.parent_id ? 0.5 : reading.own ? 0.75 : 0.05,
                                map_label: reading?.own ? `\u2068${f.properties.name}\u2069 · ${reading.value}` : f.properties.name,
                            },
                        };
                    }),
                },
            };
        }
        if (!features || !healthOn || !health) return features;
        const rank = Object.fromEntries(health.severities.map((s, i) => [s.value, i]));
        const plantColor = new Map<string, { color: string; rank: number }>();
        const unitColor = new Map<string, { color: string; rank: number }>();
        for (const c of health.cases) {
            if (hiddenConditions.includes(c.condition_id)) continue;
            const entry = { color: c.color, rank: rank[c.severity] ?? 0 };
            for (const id of c.plant_ids) if ((plantColor.get(id)?.rank ?? -1) < entry.rank) plantColor.set(id, entry);
            if (c.land_unit_id && (unitColor.get(c.land_unit_id)?.rank ?? -1) < entry.rank) unitColor.set(c.land_unit_id, entry);
        }
        return {
            ...features,
            land_units: {
                ...features.land_units,
                features: features.land_units.features.map((f) => ({ ...f, properties: { ...f.properties, color: unitColor.get(f.properties.id)?.color ?? '#a8a29e' } })),
            },
            plants: {
                ...features.plants,
                features: features.plants.features.map((f) => ({ ...f, properties: { ...f.properties, color: plantColor.get(f.properties.id)?.color ?? '#d6d3d1' } })),
            },
        };
    }, [features, healthOn, health, hiddenConditions, testsOn, tests, measurement]);

    useEffect(() => {
        if (!notice) return;
        const timer = setTimeout(() => setNotice(null), 5000);
        return () => clearTimeout(timer);
    }, [notice]);

    const refresh = useCallback(async () => {
        await loadFeatures();
        router.reload({ only: ['landUnits', 'tree', 'plantUsage', 'bounds', 'irrigationAssets'] });
    }, [loadFeatures]);

    const fail = (error: unknown) => {
        const message = error instanceof HttpError && error.status === 422 ? Object.values(error.fieldErrors())[0] : undefined;
        setNotice({ tone: 'error', text: message || t('common.error') });
    };

    const openPlant = async (id: string) => {
        try {
            const { plant } = await http.get<{ plant: Plant }>(`${urls.plants}/${id}/panel`);
            setActivePlant(plant);
            setSheet((now) => (now === 'low' ? 'half' : now));
            setActiveAssetId(null);
            setEditingPlant(false);
            setConfirmDelete(null);
        } catch (error) {
            fail(error);
        }
    };

    const taskRequest = async (task: MapTask, action: 'complete' | 'delete', applicationId?: string) => {
        setTaskBusy(task.id);
        try {
            const result =
                action === 'complete'
                    ? await http.post<{ tasks: MapTask[] }>(`${urls.tasks}/${task.id}/complete`, { fertilizer_application_id: applicationId ?? null })
                    : await http.delete<{ tasks: MapTask[] }>(`${urls.tasks}/${task.id}`);
            setTasks(result.tasks);
        } catch (error) {
            fail(error);
        } finally {
            setTaskBusy(null);
        }
    };

    const completeTask = (task: MapTask) => {
        // A fertilizer task is finished by recording what was applied.
        if (task.kind === 'fertilizer' && can.fertilizer) setFertilizer({ landUnitId: task.land_unit_id, lineId: task.plan_line_id, taskId: task.id });
        // A watering task is finished by recording the watering.
        else if (task.kind === 'irrigation' && can.irrigation) setWatering({ landUnitId: task.land_unit_id, taskId: task.id });
        else void taskRequest(task, 'complete');
    };

    const selectAsset = (id: string) => {
        setSheet((now) => (now === 'low' ? 'half' : now));
        setActiveAssetId(id);
        setActivePlant(null);
        setSelectedUnitId(null);
        setConfirmDelete(null);
    };

    const selectUnit = (id: string) => {
        setSheet('half');
        setSelectedUnitId(id);
        setActivePlant(null);
        setActiveAssetId(null);
        setConfirmDelete(null);
        const geometry = unitGeometry(id);
        if (geometry) setFocus({ key: Date.now(), bounds: geometryBounds(geometry) });
    };

    const onDrawn = async (geometry: Geometry) => {
        switch (task.kind) {
            case 'draw-unit': {
                const [w, s, e, n] = geometryBounds(geometry);
                setUnitForm({ unit: null, geometry, parentId: task.parentId ?? containingUnitId([(w + e) / 2, (s + n) / 2], features) });
                setTask({ kind: 'browse' });
                break;
            }
            case 'draw-shape':
                try {
                    await http.patch(`${urls.land_units}/${task.unitId}`, { geometry });
                    setNotice({ tone: 'success', text: t('map.shape_saved') });
                    await refresh();
                } catch (error) {
                    fail(error);
                }
                setTask({ kind: 'browse' });
                break;
            case 'add-plants':
                if (geometry.type !== 'Point') return;
                try {
                    const { plant } = await http.post<{ plant: Plant }>(urls.plants, {
                        longitude: geometry.coordinates[0],
                        latitude: geometry.coordinates[1],
                        land_unit_id: null,
                        ...newPlantCrop,
                    });
                    setActivePlant(plant);
                    setEditingPlant(false);
                    await refresh();
                } catch (error) {
                    fail(error);
                }
                break;
            case 'move-plant':
                if (geometry.type !== 'Point') return;
                try {
                    const { plant } = await http.patch<{ plant: Plant }>(`${urls.plants}/${task.plantId}`, {
                        longitude: geometry.coordinates[0],
                        latitude: geometry.coordinates[1],
                    });
                    setActivePlant(plant);
                    setNotice({ tone: 'success', text: t('plant.moved') });
                    await refresh();
                } catch (error) {
                    fail(error);
                }
                setTask({ kind: 'browse' });
                break;
            case 'grid-area':
                setGrid({ unit: null, geometry });
                setTask({ kind: 'browse' });
                break;
            case 'draw-asset':
                setAssetForm({ asset: null, type: task.type, geometry });
                setTask({ kind: 'browse' });
                break;
            case 'redraw-asset':
                try {
                    await http.patch(`${urls.irrigation_assets}/${task.assetId}`, { geometry });
                    setNotice({ tone: 'success', text: t('map.shape_saved') });
                    await refresh();
                } catch (error) {
                    fail(error);
                }
                setTask({ kind: 'browse' });
                break;
            case 'draw-outline':
                try {
                    await http.put(urls.outline, { geometry });
                    setNotice({ tone: 'success', text: t('map.outline_saved') });
                    await refresh();
                } catch (error) {
                    fail(error);
                }
                setTask({ kind: 'browse' });
                break;
            case 'select':
                try {
                    const { ids } = await http.post<{ ids: string[] }>(urls.plants_select, { geometry });
                    setSelectedIds(ids);
                    setActivePlant(null);
                    if (ids.length === 0) setNotice({ tone: 'info', text: t('selection.none_found') });
                } catch (error) {
                    fail(error);
                }
                setTask({ kind: 'browse' });
                break;
        }
    };

    const saveShape = async () => {
        if ((task.kind !== 'edit-shape' && task.kind !== 'edit-outline') || !editedShape) return;
        try {
            if (task.kind === 'edit-outline') {
                await http.put(urls.outline, { geometry: editedShape });
                setNotice({ tone: 'success', text: t('map.outline_saved') });
            } else {
                await http.patch(`${urls.land_units}/${task.unitId}`, { geometry: editedShape });
                setNotice({ tone: 'success', text: t('map.shape_saved') });
            }
            setTask({ kind: 'browse' });
            setEditedShape(null);
            setShapeDraft(null);
            await refresh();
        } catch (error) {
            fail(error);
        }
    };

    const askToDeleteUnit = async () => {
        if (!selectedUnit) return;
        try {
            const { open_tasks } = await http.get<{ open_tasks: number }>(`${urls.land_units}/${selectedUnit.id}/deletion`);
            setCancelledTasks(open_tasks);
            setConfirmDelete('unit');
        } catch (error) {
            fail(error);
        }
    };

    const deleteUnit = async () => {
        if (!selectedUnit) return;
        try {
            const result = await http.delete<{ tasks: MapTask[] }>(`${urls.land_units}/${selectedUnit.id}`);
            setTasks(result.tasks);
            setNotice({ tone: 'success', text: t('land_unit.deleted', { name: selectedUnit.name }) });
            setSelectedUnitId(null);
            setConfirmDelete(null);
            await refresh();
        } catch (error) {
            fail(error);
        }
    };

    const deleteAsset = async () => {
        if (!activeAsset) return;
        try {
            await http.delete(`${urls.irrigation_assets}/${activeAsset.id}`);
            setNotice({ tone: 'success', text: t('irrigation.deleted', { name: activeAsset.name }) });
            setActiveAssetId(null);
            setConfirmDelete(null);
            await refresh();
        } catch (error) {
            fail(error);
        }
    };

    const deletePlant = async () => {
        if (!activePlant) return;
        try {
            await http.delete(`${urls.plants}/${activePlant.id}`);
            setNotice({ tone: 'success', text: t('plant.deleted', { tag: activePlant.tag_code }) });
            setActivePlant(null);
            setConfirmDelete(null);
            await refresh();
        } catch (error) {
            fail(error);
        }
    };

    const area: DrawMode = freehand ? 'freehand' : 'polygon';
    const drawMode: DrawMode = {
        browse: 'none',
        'draw-unit': task.kind === 'draw-unit' && task.shape === 'linestring' ? 'linestring' : area,
        'draw-shape': task.kind === 'draw-shape' && task.shape === 'linestring' ? 'linestring' : area,
        'edit-shape': 'edit',
        'add-plants': 'point',
        'move-plant': 'point',
        'grid-area': area,
        select: area,
        'move-plants': 'drag',
        'draw-asset': task.kind === 'draw-asset' ? assetShape(task.type) : 'point',
        'redraw-asset': task.kind === 'redraw-asset' ? assetShape(task.type) : 'point',
        'draw-outline': area,
        'edit-outline': 'edit',
    }[task.kind] as DrawMode;

    /** The farm outline as one polygon for editing; an outline in several pieces can only be redrawn or imported. */
    const outlinePolygon: Geometry | null = features?.outline?.coordinates.length === 1 ? { type: 'Polygon', coordinates: features.outline.coordinates[0] } : null;
    const editGeometry = shapeDraft ?? (task.kind === 'edit-shape' ? unitGeometry(task.unitId) : task.kind === 'edit-outline' ? outlinePolygon : null);
    const canSmooth = (task.kind === 'edit-shape' || task.kind === 'edit-outline') && (editedShape ?? editGeometry)?.type === 'Polygon';
    const smooth = () => {
        const current = editedShape ?? editGeometry;
        if (!current) return;
        const rounded = smoothCorners(current);
        setShapeDraft(rounded);
        setEditedShape(rounded);
    };
    const removeOutline = async () => {
        try {
            await http.put(urls.outline, { geometry: null });
            setNotice({ tone: 'success', text: t('map.outline_removed') });
            startTask({ kind: 'browse' });
            await refresh();
        } catch (error) {
            fail(error);
        }
    };

    const instructions: Record<Task['kind'], string> = {
        browse: '',
        'draw-unit': task.kind === 'draw-unit' && task.shape === 'linestring' ? t('map.help.draw_line') : t('map.help.draw_area'),
        'draw-shape': task.kind === 'draw-shape' && task.shape === 'linestring' ? t('map.help.draw_line') : t('map.help.draw_area'),
        'edit-shape': t('map.help.edit_shape'),
        'add-plants': t('map.help.add_plants'),
        'move-plant': t('map.help.move_plant'),
        'grid-area': t('map.help.grid_area'),
        select: t('map.help.select'),
        'move-plants': t('map.help.move_plants'),
        'draw-asset': task.kind === 'draw-asset' && assetShape(task.type) === 'linestring' ? t('irrigation.help_line') : t('irrigation.help_point'),
        'redraw-asset': task.kind === 'redraw-asset' && assetShape(task.type) === 'linestring' ? t('irrigation.help_line') : t('irrigation.help_point'),
        'draw-outline': t('map.help.draw_outline'),
        'edit-outline': t('map.help.edit_shape'),
    };
    const instruction = drawMode === 'freehand' ? t('map.help.freehand') : instructions[task.kind];

    // Plants dragged in "Move plants" mode: saved straight away.
    const onPlantsMoved = async (positions: { id: string; longitude: number; latitude: number }[]) => {
        try {
            const { moved } = await http.post<{ moved: number }>(urls.plants_move, { positions });
            setNotice({ tone: 'success', text: t('map.plants_moved', { count: formatNumber(moved, locale) }) });
        } catch (error) {
            fail(error);
        }
        await refresh();
    };

    const startTask = (next: Task) => {
        setTask(next);
        setSheet(next.kind === 'browse' ? 'half' : 'low');
        setEditedShape(null);
        setShapeDraft(null);
        setConfirmDelete(null);
        if (next.kind !== 'add-plants') setActivePlant(null);
    };

    const toggleMapLock = async () => {
        if (!can.lock_map || lockBusy) return;
        const nextLocked = !mapLocked;
        setLockBusy(true);
        try {
            const body: Record<string, unknown> = { map_locked: nextLocked };
            if (nextLocked && currentViewRef.current) {
                body.latitude = Number(currentViewRef.current.latitude.toFixed(6));
                body.longitude = Number(currentViewRef.current.longitude.toFixed(6));
                body.map_zoom = Math.max(6, Math.min(20, Math.round(currentViewRef.current.zoom)));
            }
            const res = await http.put<{
                map_locked: boolean;
                map_zoom: number | null;
                location: { latitude: number; longitude: number } | null;
                lock_bounds: Bounds | null;
                lock_min_zoom: number | null;
            }>(urls.map_lock, body);
            setMapLocked(res.map_locked);
            setFarmLocation(res.location);
            setLockBounds(res.lock_bounds);
            setLockMinZoom(res.lock_min_zoom);
            if (res.map_locked && (task.kind === 'draw-outline' || task.kind === 'edit-outline')) {
                startTask({ kind: 'browse' });
            }
            setNotice({ tone: 'success', text: res.map_locked ? t('map.lock.locked_saved') : t('map.lock.unlocked_saved') });
        } catch (error) {
            fail(error);
        } finally {
            setLockBusy(false);
        }
    };

    const usageText = plantUsage.limit === null ? t('map.plants_count', { count: formatNumber(plantUsage.used, locale) }) : t('map.plants_of_limit', { count: formatNumber(plantUsage.used, locale), limit: formatNumber(plantUsage.limit, locale) });

    const unitShape = (unit: LandUnit) => options.land_unit_types.find((type) => type.value === unit.type)?.shape === 'LineString' ? 'linestring' : 'polygon';
    const selectedGeometry = selectedUnit ? unitGeometry(selectedUnit.id) : null;

    /** Something on the map is open: on phones its details take the place of the tabs' lists. */
    const details = Boolean(activePlant || activeAsset || selectedUnit);
    const openTab = (next: Tab) => {
        setActivePlant(null);
        setActiveAssetId(null);
        setSelectedUnitId(null);
        setConfirmDelete(null);
        if (!details && next === tab && sheet !== 'low') return setSheet('low');
        setTab(next);
        if (sheet === 'low') setSheet('half');
    };

    const toggleExpanded = () => {
        setExpanded(!expanded);
        if (!details) setSheet(expanded && task.kind === 'browse' ? 'half' : 'low');
    };

    // Escape leaves the expanded map, unless it is closing a dialog or cancelling a drawing.
    useEffect(() => {
        if (!expanded || task.kind !== 'browse') return;
        const onKey = (event: KeyboardEvent) => {
            if (event.key === 'Escape' && !document.querySelector('dialog[open]')) toggleExpanded();
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    });

    // Opened from a task on the first page: show its area, and its form when it is finished by recording amounts.
    useEffect(() => {
        const wanted = new URLSearchParams(window.location.search).get('task');
        const task = initialTasks.find((candidate) => candidate.id === wanted);
        if (!features || !task || openedTask.current === task.id) return;
        openedTask.current = task.id;
        if (task.land_unit_id) selectUnit(task.land_unit_id);
        if (task.can_complete && task.my_part !== 'done' && ((task.kind === 'fertilizer' && can.fertilizer) || (task.kind === 'irrigation' && can.irrigation))) completeTask(task);
    });

    return (
        <AppLayout title={t('map.title', { farm: farm.name })} fullWidth>
            <div className={`flex flex-col md:flex-row ${expanded ? 'fixed inset-0 z-30 bg-white' : 'h-full'}`}>
                {/* Beside the map on a computer; on phones a panel under it that can be made taller or folded away. */}
                <aside className={`order-2 flex w-full shrink-0 flex-col border-stone-200 bg-white transition-[height] max-md:rounded-t-2xl max-md:shadow-[0_-4px_14px_rgb(0_0_0/0.14)] md:order-1 md:h-full md:w-80 md:border-e ${SHEET[sheet]} ${expanded && !details ? 'md:hidden' : ''}`}>
                    <div className="hidden border-b border-stone-200 px-4 py-3 md:block">
                        <h1 className="text-lg font-semibold leading-tight">{farm.name}</h1>
                        <p className="text-xs text-stone-500">
                            <bdi>{farm.organization}</bdi> · {usageText}
                        </p>
                        {farmNav && (
                            <div className="-mx-2 mt-2">
                                <FarmSideNav nav={farmNav} colors={areaColors} columns={2} />
                            </div>
                        )}
                        {visit_request && (
                            <div className="mt-2">
                                <RequestVisitButton config={visit_request} compact />
                            </div>
                        )}
                    </div>

                    <div className="flex shrink-0 items-center gap-1 border-b border-stone-200 px-2 md:hidden">
                        <div role="tablist" aria-label={farm.name} className="flex min-w-0 flex-1">
                            {tabs.map((name) => (
                                <button
                                    key={name}
                                    type="button"
                                    role="tab"
                                    aria-selected={!details && tab === name}
                                    onClick={() => openTab(name)}
                                    className={`sf-tab flex-1 justify-center ${!details && tab === name ? 'sf-tab-open' : ''}`}
                                >
                                    <AreaIcon name={name === 'areas' ? 'map' : name} />
                                    {t(`map.tabs.${name}`)}
                                </button>
                            ))}
                        </div>
                        <button type="button" onClick={() => setSheet(sheet === 'full' ? 'low' : sheet === 'half' ? 'full' : 'half')} aria-label={sheet === 'full' ? t('map.panel_shorter') : t('map.panel_taller')} className="flex h-11 w-11 shrink-0 items-center justify-center rounded-md text-stone-600 hover:bg-stone-100">
                            <svg viewBox="0 0 24 24" aria-hidden="true" className={`h-5 w-5 transition-transform ${sheet === 'full' ? 'rotate-180' : ''}`} fill="none" stroke="currentColor" strokeWidth={2} strokeLinecap="round" strokeLinejoin="round">
                                <path d="m6 15 6-6 6 6" />
                            </svg>
                        </button>
                    </div>

                    {hasTools && task.kind === 'browse' && (
                        <div className={`grid grid-cols-2 gap-1.5 overflow-y-auto border-stone-200 p-3 max-md:min-h-0 max-md:flex-1 max-md:content-start md:shrink-0 md:border-b ${tab === 'tools' && !details ? '' : 'max-md:hidden'}`}>
                            {can.fertilizer && (
                                <Button onClick={() => setFertilizer({ landUnitId: null })} className="sf-area-button" style={areaStyle('fertilizer')}>
                                    {t('fertilizer.record')}
                                </Button>
                            )}
                            {can.irrigation && (
                                <Button onClick={() => setWatering({ landUnitId: null })} className="sf-area-button" style={areaStyle('water')}>
                                    {t('watering.record')}
                                </Button>
                            )}
                            {can.edit && (
                                <>
                                    <Button onClick={() => startTask({ kind: 'draw-unit', shape: 'polygon', parentId: selectedUnitId })}>{t('map.tools.draw_area')}</Button>
                                    <Button onClick={() => startTask({ kind: 'draw-unit', shape: 'linestring', parentId: selectedUnitId })}>{t('map.tools.draw_row')}</Button>
                                    <Button onClick={() => startTask({ kind: 'add-plants' })}>{t('map.tools.add_plants')}</Button>
                                    <Button onClick={() => startTask({ kind: 'grid-area' })}>{t('map.tools.grid')}</Button>
                                    <Button onClick={() => setImportOpen(true)}>{t('map.tools.import')}</Button>
                                    <Button onClick={() => startTask({ kind: 'select' })}>{t('map.tools.select')}</Button>
                                    <Button onClick={() => startTask({ kind: 'move-plants' })}>{t('map.tools.move_plants')}</Button>
                                    <Button onClick={() => startTask({ kind: 'draw-asset', type: options.irrigation_types[0]?.value ?? 'well' })}>{t('irrigation.add')}</Button>
                                    <Button
                                        className="col-span-2"
                                        disabled={mapLocked}
                                        title={mapLocked ? t('map.lock.outline_locked') : undefined}
                                        onClick={() => startTask(outlinePolygon ? { kind: 'edit-outline' } : { kind: 'draw-outline' })}
                                    >
                                        {outlinePolygon ? t('map.tools.edit_outline') : features?.outline ? t('map.tools.redraw_outline') : t('map.tools.draw_outline')}
                                    </Button>
                                </>
                            )}
                        </div>
                    )}

                    <div className={`min-h-0 flex-1 overflow-y-auto overscroll-contain pb-[env(safe-area-inset-bottom)] ${tab === 'tools' && !details ? 'max-md:hidden' : ''}`}>
                        {activeAsset && !activePlant ? (
                            <section className="p-4" aria-label={activeAsset.name}>
                                <div className="mb-3 flex items-start justify-between gap-2">
                                    <div className="min-w-0">
                                        <p className="flex items-center gap-1.5 text-xs text-stone-500">
                                            <span className="inline-block h-2.5 w-2.5 rounded-full" style={{ backgroundColor: assetType(activeAsset.type).color }} />
                                            {activeAsset.type_label}
                                        </p>
                                        <h2 className="truncate text-lg font-semibold">{activeAsset.name}</h2>
                                    </div>
                                    <Button variant="ghost" onClick={() => setActiveAssetId(null)} aria-label={t('common.close')}>
                                        ✕
                                    </Button>
                                </div>
                                <dl className="space-y-1 text-sm">
                                    <div className="flex justify-between gap-3">
                                        <dt className="text-stone-500">{t('irrigation.condition')}</dt>
                                        <dd style={{ color: options.asset_conditions.find((c) => c.value === activeAsset.condition)?.color }}>{activeAsset.condition_label}</dd>
                                    </div>
                                    {activeAsset.code && (
                                        <div className="flex justify-between gap-3">
                                            <dt className="text-stone-500">{t('irrigation.code')}</dt>
                                            <dd dir="ltr">{activeAsset.code}</dd>
                                        </div>
                                    )}
                                    {(
                                        [
                                            ['depth_m', activeAsset.depth_m],
                                            ['flow_rate_m3h', activeAsset.flow_rate_m3h],
                                            ['capacity_m3', activeAsset.capacity_m3],
                                            ['diameter_mm', activeAsset.diameter_mm],
                                        ] as const
                                    )
                                        .filter(([, value]) => value !== null)
                                        .map(([field, value]) => (
                                            <div key={field} className="flex justify-between gap-3">
                                                <dt className="text-stone-500">{t(`irrigation.${field}`)}</dt>
                                                <dd>{formatNumber(value as number, locale)}</dd>
                                            </div>
                                        ))}
                                    {activeAsset.length_m !== null && (
                                        <div className="flex justify-between gap-3">
                                            <dt className="text-stone-500">{t('land_unit.length')}</dt>
                                            <dd>{formatLength(activeAsset.length_m, locale, t)}</dd>
                                        </div>
                                    )}
                                    {activeAsset.equipment_name && (
                                        <div className="flex justify-between gap-3">
                                            <dt className="text-stone-500">{t('irrigation.equipment')}</dt>
                                            <dd>{activeAsset.equipment_name}</dd>
                                        </div>
                                    )}
                                </dl>
                                {activeAsset.type === 'valve' && (
                                    <div className="mt-3 text-sm">
                                        <p className="text-stone-500">{t('irrigation.waters')}</p>
                                        {activeAsset.land_unit_ids.length === 0 ? (
                                            <p className="text-amber-700">{t('irrigation.waters_none')}</p>
                                        ) : (
                                            <ul className="mt-1 flex flex-wrap gap-1">
                                                {activeAsset.land_unit_ids.map((id) => (
                                                    <li key={id} className="rounded bg-sky-50 px-2 py-0.5 text-sky-800">
                                                        {unitsById[id]?.name ?? '—'}
                                                    </li>
                                                ))}
                                            </ul>
                                        )}
                                    </div>
                                )}
                                {activeAsset.notes && <p className="mt-2 whitespace-pre-line text-sm text-stone-600">{activeAsset.notes}</p>}
                                {can.edit && (
                                    <div className="mt-4 flex flex-wrap gap-1.5">
                                        <Button onClick={() => setAssetForm({ asset: activeAsset, type: activeAsset.type, geometry: null })}>{t('common.edit')}</Button>
                                        <Button onClick={() => startTask({ kind: 'redraw-asset', assetId: activeAsset.id, type: activeAsset.type })}>{t('irrigation.redraw')}</Button>
                                        <Button variant="danger-ghost" onClick={() => setConfirmDelete('asset')}>
                                            {t('common.delete')}
                                        </Button>
                                    </div>
                                )}
                                {confirmDelete === 'asset' && (
                                    <div className="mt-3 rounded-md border border-red-200 bg-red-50 p-3 text-sm">
                                        <p>{t('irrigation.confirm_delete', { name: activeAsset.name })}</p>
                                        <div className="mt-2 flex gap-2">
                                            <Button variant="danger" onClick={deleteAsset}>
                                                {t('common.delete')}
                                            </Button>
                                            <Button onClick={() => setConfirmDelete(null)}>{t('common.cancel')}</Button>
                                        </div>
                                    </div>
                                )}
                            </section>
                        ) : activePlant ? (
                            <section className="p-4" aria-label={t('plant.panel_title')}>
                                <div className="mb-3 flex items-start justify-between gap-2">
                                    <div>
                                        <p className="text-xs text-stone-500">{t('plant.panel_title')}</p>
                                        <h2 className="text-lg font-semibold" dir="ltr">
                                            {activePlant.tag_code}
                                        </h2>
                                    </div>
                                    <Button variant="ghost" onClick={() => setActivePlant(null)} aria-label={t('common.close')}>
                                        ✕
                                    </Button>
                                </div>
                                {editingPlant ? (
                                    <PlantForm
                                        key={activePlant.id}
                                        plant={activePlant}
                                        position={null}
                                        defaultLandUnitId={null}
                                        units={landUnits}
                                        statuses={options.plant_statuses}
                                        crops={options.crops}
                                        url={urls.plants}
                                        onCancel={() => setEditingPlant(false)}
                                        onSaved={async (plant) => {
                                            setActivePlant(plant);
                                            setEditingPlant(false);
                                            setNotice({ tone: 'success', text: t('common.saved') });
                                            await refresh();
                                        }}
                                    />
                                ) : (
                                    <>
                                        <PlantDetails plant={activePlant} />
                                        <div className="mt-4 flex flex-wrap gap-1.5">
                                            <Link href={activePlant.card_url} className="inline-flex items-center rounded-md bg-green-700 sf-tap px-3 py-1.5 text-sm font-medium text-white hover:bg-green-800">
                                                {t('plant.open_card')}
                                            </Link>
                                            <a href={`${urls.labels}?ids[]=${activePlant.id}`} className="inline-flex items-center rounded-md border border-stone-300 sf-tap px-3 py-1.5 text-sm font-medium hover:bg-stone-50">
                                                {t('plant.print_label')}
                                            </a>
                                            {can.report && (
                                                <Link href={`${urls.cases}/new?plant_ids[]=${activePlant.id}`} className="inline-flex items-center rounded-md border border-red-300 sf-tap px-3 py-1.5 text-sm font-medium text-red-700 hover:bg-red-50">
                                                    {t('cases.report_problem')}
                                                </Link>
                                            )}
                                            {can.harvest && (
                                                <Button
                                                    onClick={() =>
                                                        setHarvest({
                                                            source: { plantIds: [activePlant.id] },
                                                            crop: activePlant.crop_id ? { crop_id: activePlant.crop_id, crop_variety_id: activePlant.crop_variety_id, rootstock_id: null } : null,
                                                        })
                                                    }
                                                >
                                                    {t('harvest.log')}
                                                </Button>
                                            )}
                                            {can.stages && (
                                                <Button
                                                    onClick={() =>
                                                        setStage({
                                                            source: { plantIds: [activePlant.id] },
                                                            crop: activePlant.crop_id ? { crop_id: activePlant.crop_id, crop_variety_id: activePlant.crop_variety_id, rootstock_id: null } : null,
                                                        })
                                                    }
                                                >
                                                    {t('stage.record')}
                                                </Button>
                                            )}
                                            {can.fruit && countable(activePlant.crop_id) && <Button onClick={() => setFruitCount({ plantId: activePlant.id, tag: activePlant.tag_code })}>{t('fruit.count_button')}</Button>}
                                            {can.edit && (
                                                <>
                                                    <Button onClick={() => setEditingPlant(true)}>{t('common.edit')}</Button>
                                                    <Button onClick={() => startTask({ kind: 'move-plant', plantId: activePlant.id })}>{t('plant.move')}</Button>
                                                    <Button variant="danger-ghost" onClick={() => setConfirmDelete('plant')}>
                                                        {t('common.delete')}
                                                    </Button>
                                                </>
                                            )}
                                        </div>
                                        {confirmDelete === 'plant' && (
                                            <div className="mt-3 rounded-md border border-red-200 bg-red-50 p-3 text-sm">
                                                <p>{t('plant.confirm_delete', { tag: activePlant.tag_code })}</p>
                                                <div className="mt-2 flex gap-2">
                                                    <Button variant="danger" onClick={deletePlant}>
                                                        {t('common.delete')}
                                                    </Button>
                                                    <Button onClick={() => setConfirmDelete(null)}>{t('common.cancel')}</Button>
                                                </div>
                                            </div>
                                        )}
                                    </>
                                )}
                            </section>
                        ) : (
                            <>
                                {selectedUnit && (
                                    <section className="border-b border-stone-200 p-4" aria-label={selectedUnit.name}>
                                        <div className="flex items-start justify-between gap-2">
                                            <div className="min-w-0">
                                                <p className="text-xs text-stone-500">{selectedUnit.type_label}</p>
                                                <h2 className="truncate font-semibold">{selectedUnit.name}</h2>
                                            </div>
                                            <Button variant="ghost" onClick={() => setSelectedUnitId(null)} aria-label={t('common.close')}>
                                                ✕
                                            </Button>
                                        </div>
                                        <dl className="mt-2 space-y-1 text-sm">
                                            {selectedUnit.code && (
                                                <div className="flex justify-between">
                                                    <dt className="text-stone-500">{t('land_unit.code')}</dt>
                                                    <dd dir="ltr">{selectedUnit.code}</dd>
                                                </div>
                                            )}
                                            {selectedUnit.area_m2 !== null && (
                                                <div className="flex justify-between">
                                                    <dt className="text-stone-500">{t('land_unit.area')}</dt>
                                                    <dd>{formatArea(selectedUnit.area_m2, locale, t)}</dd>
                                                </div>
                                            )}
                                            {selectedUnit.length_m !== null && (
                                                <div className="flex justify-between">
                                                    <dt className="text-stone-500">{t('land_unit.length')}</dt>
                                                    <dd>{formatLength(selectedUnit.length_m, locale, t)}</dd>
                                                </div>
                                            )}
                                            <div className="flex justify-between">
                                                <dt className="text-stone-500">{t('land_unit.plants')}</dt>
                                                <dd>{formatNumber(selectedUnit.plants, locale)}</dd>
                                            </div>
                                            {selectedUnit.crop_id && (
                                                <div className="flex justify-between gap-2">
                                                    <dt className="text-stone-500">{t('crop.crop')}</dt>
                                                    <dd>
                                                        <bdi>
                                                            {[cropsById[selectedUnit.crop_id]?.name, cropsById[selectedUnit.crop_id]?.varieties.find((v) => v.id === selectedUnit.crop_variety_id)?.name].filter(Boolean).join(' · ')}
                                                        </bdi>
                                                    </dd>
                                                </div>
                                            )}
                                            {selectedUnit.planted_on && (
                                                <div className="flex justify-between">
                                                    <dt className="text-stone-500">{t('land_unit.planted_on')}</dt>
                                                    <dd>{formatDate(selectedUnit.planted_on, locale)}</dd>
                                                </div>
                                            )}
                                        </dl>
                                        {selectedUnit.notes && <p className="mt-2 whitespace-pre-line text-sm text-stone-600">{selectedUnit.notes}</p>}
                                        {!selectedUnit.has_geometry && <p className="mt-2 text-sm text-amber-700">{t('map.no_shape')}</p>}
                                        <div className="mt-3 flex flex-wrap gap-1.5">
                                            <a href={`${urls.labels}?land_unit=${selectedUnit.id}`} className="inline-flex items-center rounded-md border border-stone-300 sf-tap px-3 py-1.5 text-sm font-medium hover:bg-stone-50">
                                                {t('land_unit.print_labels')}
                                            </a>
                                            {can.report && (
                                                <Link href={`${urls.cases}/new?land_unit_id=${selectedUnit.id}`} className="inline-flex items-center rounded-md border border-red-300 sf-tap px-3 py-1.5 text-sm font-medium text-red-700 hover:bg-red-50">
                                                    {t('cases.report_problem')}
                                                </Link>
                                            )}
                                            {can.harvest && (selectedUnit.plants > 0 || selectedUnit.crop_id) && <Button onClick={() => setHarvest({ source: { landUnitId: selectedUnit.id, name: selectedUnit.name }, crop: unitCrop(selectedUnit) })}>{t('harvest.log')}</Button>}
                                            {can.stages && (selectedUnit.plants > 0 || selectedUnit.crop_id) && <Button onClick={() => setStage({ source: { landUnitId: selectedUnit.id, name: selectedUnit.name }, crop: unitCrop(selectedUnit) })}>{t('stage.record')}</Button>}
                                            {can.fertilizer && <Button onClick={() => setFertilizer({ landUnitId: selectedUnit.id })}>{t('fertilizer.record')}</Button>}
                                            {can.irrigation && <Button onClick={() => setWatering({ landUnitId: selectedUnit.id })}>{t('watering.record')}</Button>}
                                            {can.fruit && selectedUnit.plants > 0 && <Button onClick={() => setFruitCount({ landUnitId: selectedUnit.id, name: selectedUnit.name })}>{t('fruit.count_button')}</Button>}
                                            {can.edit && (
                                                <>
                                                    <Button onClick={() => setUnitForm({ unit: selectedUnit, geometry: null, parentId: null })}>{t('common.edit')}</Button>
                                                    {selectedUnit.has_geometry ? (
                                                        <Button onClick={() => startTask({ kind: 'edit-shape', unitId: selectedUnit.id })}>{t('land_unit.edit_shape')}</Button>
                                                    ) : (
                                                        <Button onClick={() => startTask({ kind: 'draw-shape', unitId: selectedUnit.id, shape: unitShape(selectedUnit) })}>{t('land_unit.draw_shape')}</Button>
                                                    )}
                                                    <Button onClick={() => startTask({ kind: 'draw-unit', shape: 'polygon', parentId: selectedUnit.id })}>{t('land_unit.add_child')}</Button>
                                                    {selectedGeometry && selectedGeometry.type !== 'LineString' && <Button onClick={() => setGrid({ unit: selectedUnit, geometry: null })}>{t('land_unit.fill_grid')}</Button>}
                                                    <Button variant="danger-ghost" onClick={() => void askToDeleteUnit()}>
                                                        {t('common.delete')}
                                                    </Button>
                                                </>
                                            )}
                                        </div>
                                        {confirmDelete === 'unit' && (
                                            <div className="mt-3 rounded-md border border-red-200 bg-red-50 p-3 text-sm">
                                                <p>{t('land_unit.confirm_delete', { name: selectedUnit.name })}</p>
                                                {!!cancelledTasks && <p className="mt-1 font-medium">{t('land_unit.confirm_delete_tasks', { count: formatNumber(cancelledTasks, locale) })}</p>}
                                                <div className="mt-2 flex gap-2">
                                                    <Button variant="danger" onClick={deleteUnit}>
                                                        {t('common.delete')}
                                                    </Button>
                                                    <Button onClick={() => setConfirmDelete(null)}>{t('common.cancel')}</Button>
                                                </div>
                                            </div>
                                        )}
                                    </section>
                                )}
                                {tabs.includes('tasks') && (
                                    <div className={tab === 'tasks' && !details ? '' : 'max-md:hidden'}>
                                    <TaskList
                                        tasks={tasks}
                                        busyId={taskBusy}
                                        onAdd={can.tasks_manage || can.tasks_own ? () => setTaskForm({ landUnitId: selectedUnitId }) : null}
                                        onComplete={completeTask}
                                        onDelete={(task) => void taskRequest(task, 'delete')}
                                        onShowSection={selectUnit}
                                    />
                                    </div>
                                )}
                                <div className={tab === 'areas' && !details ? '' : 'max-md:hidden'}>
                                    <h2 className="px-4 pt-3 text-xs font-semibold uppercase tracking-wide text-stone-500">{t('map.areas')}</h2>
                                    <LandUnitTree tree={tree} units={unitsById} selectedId={selectedUnitId} onSelect={selectUnit} />
                                    {irrigationAssets.length > 0 && (
                                        <>
                                            <h2 className="px-4 pt-3 text-xs font-semibold uppercase tracking-wide text-stone-500">{t('irrigation.title')}</h2>
                                            <ul className="px-2 pb-3">
                                                {irrigationAssets.map((asset) => (
                                                    <li key={asset.id}>
                                                        <button
                                                            type="button"
                                                            onClick={() => {
                                                                selectAsset(asset.id);
                                                                if (asset.geometry) setFocus({ key: Date.now(), bounds: geometryBounds(asset.geometry) });
                                                            }}
                                                            className="flex min-h-11 w-full items-center gap-2 rounded px-2 py-1 text-start text-sm hover:bg-stone-50 md:min-h-8"
                                                        >
                                                            <span className="inline-block h-2.5 w-2.5 shrink-0 rounded-full" style={{ backgroundColor: assetType(asset.type).color }} />
                                                            <span className="truncate">{asset.name}</span>
                                                            <span className="ms-auto shrink-0 text-xs text-stone-500">{asset.type_label}</span>
                                                        </button>
                                                    </li>
                                                ))}
                                            </ul>
                                        </>
                                    )}
                                </div>
                            </>
                        )}
                    </div>
                </aside>

                <div className="relative order-1 min-h-0 flex-1 md:order-2">
                    <FarmMap
                        config={map}
                        initialBounds={bounds}
                        initialView={map.initial_view}
                        lockedBounds={mapLocked ? lockBounds : null}
                        lockedMinZoom={mapLocked ? lockMinZoom : null}
                        farmLocation={farmLocation}
                        features={mapFeatures}
                        drawMode={drawMode}
                        editGeometry={editGeometry}
                        highlightUnitId={selectedUnitId}
                        relatedUnitIds={activeAsset?.land_unit_ids ?? []}
                        activeAssetId={activeAssetId}
                        activePlantId={activePlant?.id ?? null}
                        selectedPlantIds={selectedIds}
                        preview={preview}
                        focus={focus}
                        overlay={imageryOverlay}
                        weakSpots={weakSpots.spots}
                        activeSpotId={activeSpotId}
                        dir={dir}
                        expanded={expanded}
                        onToggleExpanded={toggleExpanded}
                        onViewChange={(view) => {
                            currentViewRef.current = view;
                        }}
                        onDrawn={onDrawn}
                        onEditChange={setEditedShape}
                        onPlantClick={openPlant}
                        onUnitClick={selectUnit}
                        onAssetClick={selectAsset}
                        onSpotClick={setActiveSpotId}
                        describePlant={describePlant}
                        onPlantsMoved={onPlantsMoved}
                    />

                    {task.kind === 'browse' && (can.lock_map || mapLocked) && (
                        <div className="absolute start-3 top-3 z-10">
                            {can.lock_map ? (
                                <button
                                    type="button"
                                    disabled={lockBusy}
                                    aria-pressed={mapLocked}
                                    onClick={() => void toggleMapLock()}
                                    className={`inline-flex min-h-10 items-center gap-1.5 rounded-md border px-3 py-1.5 text-xs font-medium shadow md:min-h-8 ${mapLocked ? 'border-green-800 bg-green-700 text-white hover:bg-green-800' : 'border-stone-300 bg-white/95 text-stone-800 hover:bg-stone-50'} disabled:opacity-60`}
                                >
                                    <svg viewBox="0 0 20 20" fill="currentColor" className="h-3.5 w-3.5" aria-hidden="true">
                                        {mapLocked ? (
                                            <path
                                                fillRule="evenodd"
                                                d="M10 1a4.5 4.5 0 0 0-4.5 4.5V9H5a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-6a2 2 0 0 0-2-2h-.5V5.5A4.5 4.5 0 0 0 10 1Zm3 8V5.5a3 3 0 1 0-6 0V9h6Z"
                                                clipRule="evenodd"
                                            />
                                        ) : (
                                            <path d="M14.5 1A4.5 4.5 0 0 0 10 5.5V9H3a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-6a2 2 0 0 0-2-2h-1.5V5.5a3 3 0 1 1 6 0v2.75a.75.75 0 0 0 1.5 0V5.5A4.5 4.5 0 0 0 14.5 1Z" />
                                        )}
                                    </svg>
                                    <span>{mapLocked ? t('map.lock.unlock') : t('map.lock.lock')}</span>
                                </button>
                            ) : (
                                <span className="inline-flex items-center gap-1.5 rounded-md bg-stone-900/80 px-2.5 py-1 text-xs font-medium text-white shadow">
                                    <svg viewBox="0 0 20 20" fill="currentColor" className="h-3.5 w-3.5" aria-hidden="true">
                                        <path
                                            fillRule="evenodd"
                                            d="M10 1a4.5 4.5 0 0 0-4.5 4.5V9H5a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-6a2 2 0 0 0-2-2h-.5V5.5A4.5 4.5 0 0 0 10 1Zm3 8V5.5a3 3 0 1 0-6 0V9h6Z"
                                            clipRule="evenodd"
                                        />
                                    </svg>
                                    <span>{t('map.lock.locked_badge')}</span>
                                </span>
                            )}
                        </div>
                    )}

                    {task.kind !== 'browse' && (
                        <div className="absolute inset-x-0 top-3 z-10 mx-auto flex w-fit max-w-[calc(100%-7rem)] flex-wrap items-center gap-2 rounded-lg bg-white/95 px-3 py-2 md:max-w-[90%] text-sm shadow-md">
                            <span>{instruction}</span>
                            {AREA_TASKS.includes(task.kind) && (drawMode === 'polygon' || drawMode === 'freehand') && (
                                <div role="radiogroup" aria-label={t('map.draw_style')} className="flex overflow-hidden rounded-md border border-stone-300 text-xs">
                                    {([false, true] as const).map((option) => (
                                        <button
                                            key={String(option)}
                                            type="button"
                                            role="radio"
                                            aria-checked={freehand === option}
                                            onClick={() => setFreehand(option)}
                                            className={`min-h-11 px-3 py-1 md:min-h-8 ${freehand === option ? 'bg-green-700 text-white' : 'bg-white hover:bg-stone-50'}`}
                                        >
                                            {option ? t('map.tools.freehand') : t('map.tools.by_points')}
                                        </button>
                                    ))}
                                </div>
                            )}
                            {canSmooth && <Button onClick={smooth}>{t('map.tools.smooth')}</Button>}
                            {task.kind === 'edit-outline' && (
                                <Button variant="danger-ghost" onClick={removeOutline}>
                                    {t('map.tools.remove_outline')}
                                </Button>
                            )}
                            {task.kind === 'draw-asset' && (
                                <select
                                    aria-label={t('irrigation.type')}
                                    value={task.type}
                                    onChange={(e) => setTask({ kind: 'draw-asset', type: e.target.value })}
                                    className="rounded-md border border-stone-300 px-2 py-1 text-sm"
                                >
                                    {options.irrigation_types.map((o) => (
                                        <option key={o.value} value={o.value}>
                                            {o.label}
                                        </option>
                                    ))}
                                </select>
                            )}
                            {task.kind === 'add-plants' && options.crops.length > 0 && <CompactCropPicker crops={options.crops} value={newPlantCrop} onChange={setNewPlantCrop} noneLabel={t('crop.no_crop')} />}
                            {(task.kind === 'edit-shape' || task.kind === 'edit-outline') && (
                                <Button variant="primary" onClick={saveShape} disabled={!editedShape}>
                                    {t('common.save')}
                                </Button>
                            )}
                            <Button onClick={() => startTask({ kind: 'browse' })}>{task.kind === 'add-plants' || task.kind === 'move-plants' ? t('common.done') : t('common.cancel')}</Button>
                        </div>
                    )}

                    <div className="absolute bottom-10 end-3 z-10 flex flex-col items-end gap-2">
                        {urls.tests_layer && (
                            <button
                                type="button"
                                aria-pressed={testsOn}
                                onClick={() => {
                                    setTestsOn((on) => !on);
                                    setHealthOn(false);
                                    setImageryOn(false);
                                    setSheet('low');
                                }}
                                style={areaStyle('soil')}
                                className={`sf-area-button min-h-11 rounded-md border bg-white px-3 py-1.5 text-sm font-medium shadow md:min-h-9 ${testsOn ? 'sf-area-button-on' : ''}`}
                            >
                                {t('map.tests.button')}
                            </button>
                        )}
                        {urls.imagery_layer && (
                            <button
                                type="button"
                                aria-pressed={imageryOn}
                                onClick={() => {
                                    setImageryOn((on) => !on);
                                    setHealthOn(false);
                                    setTestsOn(false);
                                    setSheet('low');
                                }}
                                style={areaStyle('system')}
                                className={`sf-area-button min-h-11 rounded-md border bg-white px-3 py-1.5 text-sm font-medium shadow md:min-h-9 ${imageryOn ? 'sf-area-button-on' : ''}`}
                            >
                                {t('imagery.button')}
                            </button>
                        )}
                        {can.cases && (
                            <button
                                type="button"
                                aria-pressed={healthOn}
                                onClick={() => {
                                    setHealthOn((on) => !on);
                                    setImageryOn(false);
                                    setTestsOn(false);
                                    setSheet('low');
                                }}
                                style={areaStyle('health')}
                                className={`sf-area-button min-h-11 rounded-md border bg-white px-3 py-1.5 text-sm font-medium shadow md:min-h-9 ${healthOn ? 'sf-area-button-on' : ''}`}
                            >
                                {t('map.health.button')}
                            </button>
                        )}
                    </div>

                    {imageryOn && task.kind === 'browse' && urls.imagery && (
                        <ImageryLayerPanel
                            layer={imagery}
                            loading={imageryLoading}
                            index={imageryIndex}
                            sceneId={imagerySceneId}
                            pageUrl={urls.imagery}
                            weakSpots={weakSpots}
                            weakSpotsOn={weakSpotsOn}
                            activeSpotId={activeSpotId}
                            onWeakSpots={setWeakSpotsOn}
                            onSpot={openWeakSpot}
                            onIndex={setImageryIndex}
                            onScene={setImagerySceneId}
                            onClose={() => setImageryOn(false)}
                        />
                    )}

                    {healthOn && task.kind === 'browse' && (
                        <HealthLayerPanel
                            layer={health}
                            loading={healthLoading}
                            includeClosed={healthClosed}
                            hidden={hiddenConditions}
                            onIncludeClosed={setHealthClosed}
                            onToggle={(id) => setHiddenConditions((list) => (list.includes(id) ? list.filter((x) => x !== id) : [...list, id]))}
                            onClose={() => setHealthOn(false)}
                        />
                    )}

                    {testsOn && task.kind === 'browse' && (
                        <TestLayerPanel layer={tests} loading={testsLoading} measurement={measurement} onMeasurement={setTestsKey} onClose={() => setTestsOn(false)} />
                    )}

                    {selectedIds.length > 0 && (
                        <SelectionBar
                            ids={selectedIds}
                            units={landUnits}
                            statuses={options.plant_statuses}
                            crops={options.crops}
                            canEdit={can.edit}
                            onHarvest={can.harvest ? () => setHarvest({ source: { plantIds: selectedIds }, crop: sharedCrop(selectedIds) }) : null}
                            onStage={can.stages ? () => setStage({ source: { plantIds: selectedIds }, crop: sharedCrop(selectedIds) }) : null}
                            onDesucker={can.stems && matCount(selectedIds) > 0 ? () => setDesucker(selectedIds) : null}
                            bulkUrl={urls.plants_bulk}
                            labelsUrl={urls.labels}
                            reportUrl={can.report ? `${urls.cases}/new` : null}
                            onClear={() => setSelectedIds([])}
                            onDone={async (message) => {
                                setSelectedIds([]);
                                setNotice({ tone: 'success', text: message });
                                await refresh();
                            }}
                            onError={fail}
                        />
                    )}

                    {(notice || loadError) && (
                        <div className={`absolute inset-x-0 z-20 mx-auto w-fit max-w-[90%] ${selectedIds.length > 0 ? 'bottom-40' : 'bottom-20'}`}>
                            {loadError ? <Alert>{t('map.load_failed')}</Alert> : notice && <Alert tone={notice.tone}>{notice.text}</Alert>}
                        </div>
                    )}
                </div>
            </div>

            {unitForm && (
                <LandUnitForm
                    open
                    unit={unitForm.unit}
                    geometry={unitForm.geometry}
                    defaultParentId={unitForm.parentId}
                    units={landUnits}
                    types={options.land_unit_types}
                    crops={options.crops}
                    createUrl={urls.land_units}
                    onClose={() => setUnitForm(null)}
                    onSaved={async (unit) => {
                        setUnitForm(null);
                        setSelectedUnitId(unit.id);
                        setNotice({ tone: 'success', text: t('common.saved') });
                        await refresh();
                    }}
                />
            )}

            {assetForm && (
                <IrrigationAssetForm
                    asset={assetForm.asset}
                    type={assetForm.type}
                    geometry={assetForm.geometry}
                    types={options.irrigation_types}
                    conditions={options.asset_conditions}
                    units={landUnits}
                    pumps={options.pumps}
                    url={urls.irrigation_assets}
                    onClose={() => setAssetForm(null)}
                    onSaved={async (asset) => {
                        setAssetForm(null);
                        setNotice({ tone: 'success', text: t('common.saved') });
                        await refresh();
                        setActiveAssetId(asset.id);
                        setActivePlant(null);
                        setSelectedUnitId(null);
                    }}
                />
            )}

            {stage && (
                <StageDialog
                    source={stage.source}
                    crop={stage.crop}
                    crops={options.crops}
                    url={urls.stage_observations}
                    onClose={() => setStage(null)}
                    onSaved={async (result) => {
                        setStage(null);
                        setNotice({ tone: result.deviation_days !== null && result.deviation_days !== 0 ? 'info' : 'success', text: stageResultText(result, t, locale) });
                        if (activePlant) await openPlant(activePlant.id);
                    }}
                />
            )}

            {fertilizer && (
                <FertilizerDialog
                    landUnitId={fertilizer.landUnitId}
                    units={landUnits}
                    options={options.fertilizer}
                    warehouses={options.harvest.warehouses}
                    url={urls.fertilizer_applications}
                    manageUrl={urls.warehouses_manage}
                    initialLineId={fertilizer.lineId ?? null}
                    sectionOnly={!!fertilizer.taskId}
                    onClose={() => setFertilizer(null)}
                    onSaved={(applicationId) => {
                        const task = fertilizer.taskId ? tasks.find((item) => item.id === fertilizer.taskId) : undefined;
                        setFertilizer(null);
                        setNotice({ tone: 'success', text: t('fertilizer.saved') });
                        if (task) void taskRequest(task, 'complete', applicationId);
                    }}
                />
            )}

            {watering && (
                <WateringDialog
                    landUnitId={watering.landUnitId}
                    units={landUnits}
                    options={options.irrigation}
                    url={urls.waterings}
                    onClose={() => setWatering(null)}
                    onSaved={() => {
                        const task = watering.taskId ? tasks.find((item) => item.id === watering.taskId) : undefined;
                        setWatering(null);
                        setNotice({ tone: 'success', text: t('watering.saved') });
                        if (task) void taskRequest(task, 'complete');
                    }}
                />
            )}

            {taskForm && (
                <TaskForm
                    url={urls.tasks}
                    units={landUnits}
                    landUnitId={taskForm.landUnitId}
                    workers={can.tasks_manage ? options.task_workers : []}
                    onClose={() => setTaskForm(null)}
                    onSaved={(next) => {
                        setTaskForm(null);
                        setTasks(next);
                    }}
                />
            )}

            {desucker && (
                <DesuckerDialog
                    url={urls.desuckerings}
                    plantIds={desucker}
                    mats={matCount(desucker)}
                    canPlanNext={can.tasks_manage}
                    workers={options.task_workers}
                    units={landUnits}
                    landUnitId={null}
                    onClose={() => setDesucker(null)}
                    onSaved={(recorded, nextDue) => {
                        setDesucker(null);
                        setSelectedIds([]);
                        setNotice({
                            tone: 'success',
                            text: nextDue
                                ? t('stems.desucker_saved_next', { count: formatNumber(recorded, locale), date: formatDate(nextDue, locale) })
                                : t('stems.desucker_saved', { count: formatNumber(recorded, locale) }),
                        });
                    }}
                />
            )}

            {fruitCount && (
                <FruitCountDialog
                    source={
                        'plantId' in fruitCount
                            ? { ...fruitCount, url: `/farms/${farm.id}/plants/${fruitCount.plantId}/fruit-counts` }
                            : { ...fruitCount, url: urls.fruit_counts, samplesUrl: `/farms/${farm.id}/land-units/${fruitCount.landUnitId}/sample-plants` }
                    }
                    onClose={() => setFruitCount(null)}
                    onSaved={(estimate) => {
                        setFruitCount(null);
                        setNotice({ tone: 'success', text: t('fruit.saved', { estimate: formatNumber(estimate, locale) }) });
                    }}
                />
            )}
            {harvest && (
                <HarvestDialog
                    source={harvest.source}
                    crop={harvest.crop}
                    crops={options.crops}
                    options={options.harvest}
                    url={urls.harvests}
                    manageUrl={urls.warehouses_manage}
                    mats={'plantIds' in harvest.source ? matCount(harvest.source.plantIds) : 0}
                    onClose={() => setHarvest(null)}
                    onSaved={(lots) => {
                        setHarvest(null);
                        setNotice({ tone: 'success', text: t('harvest.saved', { lots: lots.join(locale === 'ar' ? '، ' : ', ') }) });
                    }}
                />
            )}

            {grid && (
                <GridDialog
                    open
                    unit={grid.unit}
                    geometry={grid.geometry}
                    patterns={options.grid_patterns}
                    crops={options.crops}
                    url={urls.grid}
                    onPreview={setPreview}
                    onClose={() => setGrid(null)}
                    onSaved={async (count) => {
                        setGrid(null);
                        setNotice({ tone: 'success', text: t('grid.saved', { count: formatNumber(count, locale) }) });
                        await refresh();
                    }}
                />
            )}

            {importOpen && (
                <ImportDialog
                    open
                    units={landUnits}
                    types={options.land_unit_types}
                    extensions={options.import_extensions}
                    urls={{ plants: urls.import, areas: urls.land_units_import, template: urls.import_template, outline: can.edit && !mapLocked ? urls.outline_import : null }}
                    onPreview={setPreview}
                    onClose={() => setImportOpen(false)}
                    onSaved={async (message) => {
                        setImportOpen(false);
                        setNotice({ tone: 'success', text: message });
                        await refresh();
                    }}
                />
            )}
        </AppLayout>
    );
}

import type { Feature, FeatureCollection, Geometry, LineString, MultiPolygon, Point, Polygon } from 'geojson';

export type { Feature, FeatureCollection, Geometry, LineString, Point, Polygon };

export interface Option {
    value: string;
    label: string;
}

export interface LandUnitTypeOption extends Option {
    color: string;
    shape: 'Polygon' | 'LineString';
    /** Suggested type for an area drawn inside one of this type. */
    child_default: string;
}

export interface StatusOption extends Option {
    color: string;
}

export interface CatalogueItem {
    id: string;
    name: string;
    /** Hidden items are kept for plants that already use them, but not offered. */
    active: boolean;
}

export interface CropOption extends CatalogueItem {
    code: string;
    category: string;
    harvest_part?: string;
    /** Stems kept per mat; null when the crop does not grow in mats. */
    max_stems?: number | null;
    image_url: string | null;
    varieties: CatalogueItem[];
    rootstocks: CatalogueItem[];
    stages: { id: string; code: string; name: string }[];
}

export interface CropSelection {
    crop_id: string | null;
    crop_variety_id: string | null;
    rootstock_id: string | null;
}

export interface HarvestOptions {
    grades: Option[];
    warehouses: (Option & { shared: boolean })[];
    units: Option[];
    can_override_phi: boolean;
    /** Open harvest plans (and qat cuts) this harvest can fulfil. */
    plans: (Option & { land_unit_id: string | null; crop_id: string })[];
    flush_triggers: Option[];
    /** Whether the person may record a sale straight from the field. */
    can_sell: boolean;
}

export interface MapOptions {
    crops: CropOption[];
    harvest: HarvestOptions;
    fertilizer: FertilizerOptions;
    irrigation: IrrigationOptions;
    task_workers: Option[];
    land_unit_types: LandUnitTypeOption[];
    plant_statuses: StatusOption[];
    grid_patterns: Option[];
    import_extensions: string[];
    max_batch: number;
    irrigation_types: IrrigationTypeOption[];
    asset_conditions: StatusOption[];
    pumps: { id: string; name: string }[];
}

export interface LandUnit {
    id: string;
    parent_id: string | null;
    type: string;
    type_label: string;
    name: string;
    code: string | null;
    area_m2: number | null;
    length_m: number | null;
    color: string;
    notes: string | null;
    has_geometry: boolean;
    plants: number;
    /** The crop sown on the whole area, when its plants are not on the map one by one. */
    crop_id: string | null;
    crop_variety_id: string | null;
    planted_on: string | null;
}

export interface TreeNode {
    id: string;
    children: TreeNode[];
}

export interface PlantGrowth {
    expected: string[];
    calendar: string | null;
    last: { stage: string; observed_on: string; deviation_days: number | null } | null;
}

/** Running spray intervals: re-entry (REI) and pre-harvest (PHI). */
export interface PlantSafety {
    no_entry: string | null;
    no_harvest: string | null;
}

export interface Plant {
    growth?: PlantGrowth;
    safety?: PlantSafety;
    id: string;
    tag_code: string;
    status: string;
    status_label: string;
    status_color: string;
    land_unit_id: string | null;
    crop_id: string | null;
    crop_variety_id: string | null;
    rootstock_id: string | null;
    crop: { id: string; code: string; name: string; image_url: string | null } | null;
    variety_name: string | null;
    rootstock_name: string | null;
    land_unit_path: { id: string; name: string; type: string }[];
    longitude: number | null;
    latitude: number | null;
    row_no: number | null;
    position_no: number | null;
    planted_at: string | null;
    source: string | null;
    health_score: number | null;
    height_cm: number | null;
    canopy_diameter_cm: number | null;
    trunk_circumference_cm: number | null;
    notes: string | null;
    created_at: string | null;
    updated_at: string | null;
    /** Banana mats: stems kept, standing, and with a bunch. Null for other crops. */
    stems?: { max: number; standing: number; with_bunch: number } | null;
    tag_url: string;
    qr_url: string;
    card_url: string;
}

export interface Basemap {
    tiles: string;
    attribution: string;
    max_zoom: number;
}

export interface MapConfig {
    basemap: Basemap;
    default_center: [number, number];
    default_zoom: number;
    initial_view?: { center: [number, number]; zoom: number } | null;
    lock_bounds?: Bounds | null;
    lock_min_zoom?: number | null;
}

export interface PlantFeatureProperties {
    id: string;
    tag: string;
    status: string;
    color: string;
    land_unit_id: string | null;
    crop: string | null;
    variety: string | null;
    row: number | null;
    pos: number | null;
    planted: string | null;
    health: number | null;
    /** Banana mats: stems standing and how many carry a bunch. */
    stems?: number | null;
    bunches?: number | null;
}

export interface MapFeatures {
    /** The farm's own outline. */
    outline: MultiPolygon | null;
    land_units: FeatureCollection<Geometry, { id: string; parent_id: string | null; type: string; name: string; color: string; fill_opacity?: number; map_label?: string; label_point: [number, number] | null }>;
    plants: FeatureCollection<Point, PlantFeatureProperties>;
    irrigation: FeatureCollection<Geometry, { id: string; type: string; name: string; color: string; condition: string }>;
}

export interface IrrigationTypeOption {
    value: string;
    label: string;
    color: string;
    shape: 'Point' | 'LineString';
    fields: string[];
}

export interface IrrigationAsset {
    id: string;
    type: string;
    type_label: string;
    name: string;
    code: string | null;
    condition: string;
    condition_label: string;
    depth_m: number | null;
    capacity_m3: number | null;
    flow_rate_m3h: number | null;
    diameter_mm: number | null;
    length_m: number | null;
    equipment_id: string | null;
    equipment_name: string | null;
    land_unit_ids: string[];
    notes: string | null;
    geometry: Geometry | null;
}

export type Bounds = [number, number, number, number];

interface TimelineBase {
    id: string;
    date: string;
    at: string;
    by: string | null;
}

export type TimelineEntry =
    | (TimelineBase & { type: 'added'; planted_at: string | null })
    | (TimelineBase & { type: 'changed'; changes: { field: string; from: string | null; to: string | null }[]; with_others?: number })
    | (TimelineBase & {
          type: 'stage';
          stage: string;
          deviation_days: number | null;
          expected_from: string | null;
          expected_to: string | null;
          with_others: number;
          body: string | null;
      })
    | (TimelineBase & {
          type: 'harvest';
          crop: string | null;
          area: string | null;
          with_others: number;
          lots: { code: string; grade: string | null; quantity: number; unit: string }[];
          body: string | null;
      })
    | (TimelineBase & {
          type: 'fertilizer';
          item: string | null;
          method: string;
          area: string | null;
          quantity: number;
          unit: string;
          plan: string | null;
          body: string | null;
      })
    | (TimelineBase & {
          type: 'treatment' | 'task' | 'watering';
          title: string;
          details: string[];
          area: string | null;
          applications: { date: string | null; products: string }[];
          body: string | null;
      })
    | (TimelineBase & { type: 'stem'; text: string; body: string | null })
    | (TimelineBase & { type: 'fruit_count'; stage: string; method: string; count: number; sampled: boolean; body: string | null })
    | (TimelineBase & {
          type: 'note';
          note_id: string;
          body: string | null;
          photos: { id: string; url: string }[];
          can_delete: boolean;
      });

export interface FertilizerPlanLine {
    id: string;
    item_id: string;
    item: string | null;
    method: string;
    stage: string | null;
    timing: string | null;
    /** Stage, timing, how often and for trees of which age, in words. */
    schedule: string;
    due_now: boolean;
    amounts: { land_unit_id: string | null; quantity: number; unit: string }[];
}

export interface FertilizerOptions {
    plans: { id: string; name: string; crop: string | null; approval: 'approved' | 'changed' | 'not_approved'; lines: FertilizerPlanLine[] }[];
    items: (Option & { dimension: string; default_unit: string })[];
    methods: Option[];
    units: { mass: Option[]; volume: Option[] };
}

export interface IrrigationOptions {
    plans: {
        id: string;
        name: string;
        crop: string | null;
        land_unit_id: string | null;
        /** The plan's own area, or the one that holds all of its crop. */
        area_id: string | null;
        lines: { id: string; method: string; stage: string | null; summary: string; irrigation_asset_id: string | null; hours: number | null; due_now: boolean }[];
    }[];
    methods: Option[];
    sources: Option[];
}

export interface MapTask {
    id: string;
    title: string;
    description: string | null;
    kind: 'general' | 'fertilizer' | 'maintenance' | 'treatment' | 'follow_up' | 'irrigation' | 'sampling';
    kind_label: string;
    status: 'open' | 'done' | 'cancelled';
    due_on: string | null;
    overdue: boolean;
    land_unit_id: string | null;
    land_unit: string | null;
    plan_line_id: string | null;
    assignees: { name: string | null; done: boolean }[];
    my_part: 'open' | 'done' | null;
    can_complete: boolean;
    can_delete: boolean;
    /** Treatment and follow-up tasks are done on their own page. */
    action_url: string | null;
    /** Re-entry interval still running in the task's area. */
    no_entry: string | null;
}

/** One case on the map's health layer. */
export interface HealthLayerCase {
    id: string;
    reference: string;
    status: string;
    status_label: string;
    closed: boolean;
    severity: string;
    color: string;
    condition_id: string;
    condition: string | null;
    plant_ids: string[];
    land_unit_id: string | null;
    url: string;
}

/** The latest soil or leaf number that applies to one area of the map. */
export interface TestReading {
    value: number;
    level: string;
    color: string;
    method: string | null;
    depth: string | null;
    /** Leaves: the crop they were taken from. */
    crop: string | null;
    date: string;
    /** The test in the organization panel, for those who may open it. */
    url: string | null;
}

export interface TestLayerMeasurement {
    key: string;
    label: string;
    kind: string;
    kind_label: string;
    unit: string | null;
    /** The whole farm's own number. */
    farm: TestReading | null;
    /** "own": tested itself; otherwise the number comes from the area or farm around it. */
    areas: (TestReading & { id: string; name: string; own: boolean })[];
}

export interface TestLayer {
    measurements: TestLayerMeasurement[];
    levels: { value: string; label: string; color: string }[];
}

export interface HealthLayer {
    conditions: { id: string; name: string }[];
    severities: { value: string; label: string; color: string }[];
    cases: HealthLayerCase[];
}

import type { Geometry } from '../../types/farm';

export type VegetationIndex = 'ndvi' | 'ndre' | 'ndwi' | 'evi';

export interface IndexLegend {
    index: VegetationIndex;
    stops: [number, string][];
}

export interface ImageryScene {
    id: string;
    date: string;
    platform: string | null;
    cloud: number | null;
    /** Null for older images that were not checked for weak spots. */
    weak_spots_url: string | null;
    overlays: Partial<Record<VegetationIndex, { url: string; coordinates: [number, number][] }>>;
}

/** A patch inside an area that is well below the rest of that area in one image. */
export interface WeakSpot {
    id: string;
    land_unit_id: string;
    area: string;
    area_m2: number;
    value: number;
    usual: number;
    /** Clear images of the area shortly before this one, and how many of them had the same spot. */
    earlier: number;
    seen: number;
    geometry: Geometry;
    case_url: string | null;
}

export interface ImageryLayer {
    scenes: ImageryScene[];
    legends: IndexLegend[];
}

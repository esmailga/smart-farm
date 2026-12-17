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
    overlays: Partial<Record<VegetationIndex, { url: string; coordinates: [number, number][] }>>;
}

export interface ImageryLayer {
    scenes: ImageryScene[];
    legends: IndexLegend[];
}

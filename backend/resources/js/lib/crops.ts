/**
 * Artwork for the 18 platform crops: small hand-drawn SVGs in public/images/crops,
 * about 1-2 kB each. Crops added later without their own artwork get default.svg.
 * The crop catalogue (Phase 2) stores each crop's code; an uploaded image can
 * later replace the built-in artwork through CropIcon's `src`.
 */
export const CROP_ARTWORK = [
    'mango',
    'banana',
    'date_palm',
    'grape',
    'pomegranate',
    'coffee',
    'qat',
    'orange',
    'tangerine',
    'tomato',
    'potato',
    'onion',
    'cucumber',
    'sweet_pepper',
    'zucchini',
    'chili',
    'carrot',
    'eggplant',
] as const;

export type CropArtworkCode = (typeof CROP_ARTWORK)[number];

const known = new Set<string>(CROP_ARTWORK);

export const DEFAULT_CROP_ARTWORK = '/images/crops/default.svg';

export function cropArtworkUrl(code: string | null | undefined): string {
    return code && known.has(code) ? `/images/crops/${code}.svg` : DEFAULT_CROP_ARTWORK;
}

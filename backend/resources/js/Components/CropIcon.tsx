import { useState } from 'react';
import { cropArtworkUrl, DEFAULT_CROP_ARTWORK } from '../lib/crops';

interface Props {
    /** Crop code from the catalogue, e.g. "date_palm". Unknown codes show the default artwork. */
    code?: string | null;
    /** Crop name in the interface language, used as the image's text alternative. */
    label: string;
    /** An uploaded image that replaces the built-in artwork. */
    src?: string | null;
    /** Width and height in CSS pixels. */
    size?: number;
    /** Hide from screen readers when the crop name is already written next to the icon. */
    decorative?: boolean;
    className?: string;
}

/**
 * Crop artwork for plant cards, map popups and crop pickers. The SVGs are static
 * files, so the browser caches them once and loads them lazily.
 */
export function CropIcon({ code, label, src, size = 24, decorative = false, className = '' }: Props) {
    const preferred = src || cropArtworkUrl(code);
    const [failed, setFailed] = useState<string | null>(null);
    const url = failed === preferred ? DEFAULT_CROP_ARTWORK : preferred;

    return (
        <img
            src={url}
            width={size}
            height={size}
            alt={decorative ? '' : label}
            title={decorative ? undefined : label}
            loading="lazy"
            decoding="async"
            draggable={false}
            onError={() => url !== DEFAULT_CROP_ARTWORK && setFailed(preferred)}
            className={`inline-block shrink-0 select-none object-contain ${className}`}
        />
    );
}

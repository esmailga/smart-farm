import { useEffect, useRef, useState } from 'react';
import { http } from '../../lib/http';
import type { VegetationIndex, WeakSpot } from './types';

export type WeakSpotsState = { status: 'off' | 'loading' | 'unchecked' | 'error'; spots: [] } | { status: 'ready'; spots: WeakSpot[] };

const NONE: [] = [];

/** Weak spots of one image and index. Answers are kept, so moving the date slider back and forth asks once per image. */
export function useWeakSpots(on: boolean, url: string | null | undefined, index: VegetationIndex): WeakSpotsState {
    const cache = useRef(new Map<string, WeakSpot[]>());
    const [failed, setFailed] = useState<string | null>(null);
    const [, setLoaded] = useState(0);
    const key = on && url ? `${url}?index=${index}` : null;

    useEffect(() => {
        if (!key || cache.current.has(key)) return;
        let current = true;
        setFailed(null);
        // A short wait: dragging the slider passes many images.
        const timer = setTimeout(() => {
            http.get<{ spots: WeakSpot[] }>(key)
                .then(({ spots }) => {
                    cache.current.set(key, spots);
                    if (current) setLoaded((n) => n + 1);
                })
                .catch(() => current && setFailed(key));
        }, 200);
        return () => {
            current = false;
            clearTimeout(timer);
        };
    }, [key]);

    if (!on || url === undefined) return { status: 'off', spots: NONE };
    if (!key) return { status: 'unchecked', spots: NONE };
    const spots = cache.current.get(key);
    if (spots) return { status: 'ready', spots };
    return { status: failed === key ? 'error' : 'loading', spots: NONE };
}

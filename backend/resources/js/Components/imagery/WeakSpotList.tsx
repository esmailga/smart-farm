import { Link } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';
import { formatArea } from '../../lib/measure';
import type { VegetationIndex } from './types';
import type { WeakSpotsState } from './useWeakSpots';

interface Props {
    state: WeakSpotsState;
    index: VegetationIndex;
    activeId: string | null;
    onOpen: (id: string) => void;
}

/** The weak spots outlined on the map, largest first. Opening one shows it on the map and offers a health case. */
export default function WeakSpotList({ state, index, activeId, onOpen }: Props) {
    const { t, locale } = useTranslation();
    const active = useRef<HTMLLIElement>(null);
    // A spot clicked on the map may be further down the list.
    useEffect(() => {
        // Newer browsers return a promise here, which must not become the effect's clean-up.
        active.current?.scrollIntoView({ block: 'nearest' });
    }, [activeId]);

    if (state.status === 'off') return null;
    if (state.status !== 'ready') return <p className="text-xs text-stone-500">{state.status === 'error' ? t('common.error') : t(`imagery.weak.${state.status}`)}</p>;
    if (state.spots.length === 0) return <p className="text-xs text-stone-500">{t('imagery.weak.none')}</p>;

    const num = (value: number) => `\u2066${formatNumber(value, locale, 2)}\u2069`;
    return (
        <>
            <p className="text-xs text-stone-500">{t('imagery.weak.about')}</p>
            <ul className="divide-y divide-stone-100 border-y border-stone-100">
                {state.spots.map((spot) => (
                    <li key={spot.id} ref={spot.id === activeId ? active : undefined} className={spot.id === activeId ? '-mx-3 bg-red-50 px-3' : ''}>
                        <button type="button" aria-pressed={spot.id === activeId} onClick={() => onOpen(spot.id)} className="block min-h-11 w-full py-1.5 text-start hover:text-red-800">
                            <span className="flex items-baseline justify-between gap-2">
                                <bdi className="truncate font-medium">{spot.area}</bdi>
                                <span className="shrink-0">{formatArea(spot.area_m2, locale, t)}</span>
                            </span>
                            <span className="block text-xs text-stone-600">{t('imagery.weak.values', { index: index.toUpperCase(), value: num(spot.value), usual: num(spot.usual) })}</span>
                            <span className="block text-xs text-stone-500">
                                {spot.earlier === 0 ? t('imagery.weak.no_history') : t(spot.seen === 0 ? 'imagery.weak.new' : 'imagery.weak.seen', { seen: spot.seen, earlier: spot.earlier })}
                            </span>
                        </button>
                        {spot.id === activeId && spot.case_url && (
                            <Link href={spot.case_url} className="sf-tap mb-2 inline-block rounded-md border border-red-300 bg-white px-3 py-1.5 font-medium text-red-700 hover:bg-red-50">
                                {t('imagery.open_case')}
                            </Link>
                        )}
                    </li>
                ))}
            </ul>
        </>
    );
}

import { usePage } from '@inertiajs/react';
import { createContext, useContext } from 'react';
import type { SharedProps } from '../types';

export type PanelProps = Pick<SharedProps, 'locale' | 'dir' | 'translations' | 'areaColors'>;

/** Set where a component stands on a Filament panel page instead of a page of the web app. */
export const PanelContext = createContext<PanelProps | null>(null);

/** What every page of the web app gets from the server; on a panel page, what the panel gave. */
export function useShared(): PanelProps {
    const panel = useContext(PanelContext);
    // A component never moves between the two, so the same hooks run every time.
    return panel ?? usePage<SharedProps>().props;
}

/** Links on a panel page load the whole page: there is no Inertia page to swap. */
export function useOnPanel(): boolean {
    return useContext(PanelContext) !== null;
}

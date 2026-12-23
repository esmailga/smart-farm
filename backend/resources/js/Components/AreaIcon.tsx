import type { FarmPageLink } from '../types';

const PATHS: Record<FarmPageLink['key'] | 'tasks' | 'tools' | 'home' | 'farms' | 'organization' | 'admin', string> = {
    map: 'M9 4 3 6.5v13L9 17l6 3 6-2.5v-13L15 7 9 4Zm0 0v13m6-10v13',
    harvests: 'M4 10h16l-1.5 9.5h-13L4 10Zm4 0 4-6 4 6m-6 3.5v3m4-3v3',
    fruit: 'M12 8c-2-2-7-1.500-7 4.500C5 17 8 21 10.500 21c.8 0 1-.5 1.500-.5s.7.5 1.500.5C16 21 19 17 19 12.500 19 6.500 14 6 12 8Zm0 0c0-2 1-4 3-5',
    cases: 'M12 20.500C7 17 3.500 13.500 3.500 9.500A4.500 4.500 0 0 1 12 7a4.500 4.500 0 0 1 8.500 2.500c0 4-3.500 7.500-8.500 11ZM12 10v5m-2.500-2.500h5',
    weather: 'M7 18a4 4 0 0 1-.5-8A5.500 5.500 0 0 1 17 9.500 4.250 4.250 0 0 1 17 18H7Z',
    imagery: 'M4 5h16v14H4V5Zm0 11 4.500-5 4 4.500 2.500-2.500 5 5M15.500 9h.01',
    analytics: 'M4 4v16h16M8 16v-4m4 4V8m4 8v-6',
    tasks: 'm4 6 1.500 1.500L8 5M4 12l1.500 1.500L8 11m-4 7 1.500 1.500L8 17m4-10h8m-8 6h8m-8 6h8',
    home: 'm4 11 8-7 8 7v9h-5.500v-6h-5v6H4v-9Z',
    farms: 'M4 5h7v6H4V5Zm9 0h7v6h-7V5ZM4 13h7v6H4v-6Zm9 0h7v6h-7v-6Z',
    organization: 'M5 20V4h9v16m0-11h5v11M3 20h18M8 8h3m-3 4h3m-3 4h3',
    admin: 'M12 3.500 5 6v5.500c0 4.500 3 7.500 7 9 4-1.500 7-4.500 7-9V6l-7-2.500Zm-3 8.500 2 2 4-4',
    tools: 'm4 20 1-4L16 5l3 3L8 19l-4 1Zm10-13 3 3',
};

/** Line icon beside an area's name. Decorative: the name is always written next to it. */
export default function AreaIcon({ name }: { name: keyof typeof PATHS }) {
    return (
        <svg viewBox="0 0 24 24" aria-hidden="true" className="h-4.5 w-4.5 shrink-0" fill="none" stroke="currentColor" strokeWidth={1.8} strokeLinecap="round" strokeLinejoin="round">
            <path d={PATHS[name]} />
        </svg>
    );
}

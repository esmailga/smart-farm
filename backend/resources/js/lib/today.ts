import { usePage } from '@inertiajs/react';
import { useCallback } from 'react';
import type { SharedProps } from '../types';

/** The date (2026-12-24) where the farm is. The browser's own UTC date is still yesterday until 3 AM in Yemen. */
export function todayIn(timeZone: string, now: Date = new Date()): string {
    const parts = Object.fromEntries(
        new Intl.DateTimeFormat('en-u-ca-gregory-nu-latn', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(now).map((p) => [p.type, p.value]),
    );
    return `${parts.year}-${parts.month}-${parts.day}`;
}

/** Asked again each time, so a page left open overnight moves on to the new day. */
export function useToday(): () => string {
    const { timezone } = usePage<SharedProps>().props;

    return useCallback(() => todayIn(timezone), [timezone]);
}

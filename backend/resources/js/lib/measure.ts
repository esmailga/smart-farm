import { formatNumber } from './format';

type Translate = (key: string, replacements?: Record<string, string | number>) => string;

/** "6,000 m²" or "2.5 ha (25,000 m²)" in the interface language. */
export function formatArea(m2: number, locale: string, t: Translate): string {
    if (m2 >= 10_000) {
        return t('units.area_ha', { ha: formatNumber(m2 / 10_000, locale, 2), m2: formatNumber(m2, locale) });
    }
    return t('units.area_m2', { m2: formatNumber(m2, locale) });
}

export function formatLength(m: number, locale: string, t: Translate): string {
    return t('units.length_m', { m: formatNumber(m, locale, 1) });
}

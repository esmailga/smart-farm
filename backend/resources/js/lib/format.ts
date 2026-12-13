/**
 * Numbers and dates in the interface language. Western digits are used in both
 * languages for now (Arabic-Indic digits are a planned per-user option).
 */
function numberLocale(locale: string): string {
    return `${locale}-u-nu-latn`;
}

export function formatNumber(value: number, locale: string, maximumFractionDigits = 0): string {
    return new Intl.NumberFormat(numberLocale(locale), { maximumFractionDigits }).format(value);
}

export function formatDate(value: string, locale: string): string {
    // Date-only values (YYYY-MM-DD) are shown as that calendar day, whatever the browser's time zone.
    const date = /^\d{4}-\d{2}-\d{2}$/.test(value) ? new Date(`${value}T12:00:00`) : new Date(value);
    return new Intl.DateTimeFormat(numberLocale(locale), { dateStyle: 'medium' }).format(date);
}

export function formatDateTime(value: string, locale: string): string {
    return new Intl.DateTimeFormat(numberLocale(locale), { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value));
}

import { Link } from '@inertiajs/react';
import { useState, type PropsWithChildren, type ReactNode } from 'react';
import AppLayout from '../../Layouts/AppLayout';
import { useTranslation } from '../../lib/i18n';
import { formatNumber } from '../../lib/format';
import { Alert, areaChipClass, Button, buttonClass, DataTable as Table } from '../ui';

export interface AnalyticsProps<T> {
    farm: { id: string; name: string; map_url: string | null };
    tab: string;
    tabs: { key: string; url: string; included: boolean }[];
    included: boolean;
    advanced: boolean;
    problems: string[];
    data: T | null;
    urls: { export: string | null; upgrade: string | null; costs: string | null };
}

/** A choice that can be ticked, big enough for a finger. */
export function choiceClass(on: boolean, off = false): string {
    return `flex min-h-11 items-center gap-2 rounded-md border px-3 py-1 text-sm md:min-h-9 ${on ? 'border-green-700 bg-green-50' : 'border-stone-300 bg-white'} ${off ? 'opacity-50' : 'cursor-pointer'}`;
}

/** The frame every analysis shares: where you are, the other analyses, and its files. */
export default function AnalyticsPage({
    page,
    intro,
    children,
    actions,
    exportQuery,
}: PropsWithChildren<{ page: AnalyticsProps<unknown>; intro: string; actions?: ReactNode; exportQuery?: string | null }>) {
    const { t } = useTranslation();
    const { farm, tab, tabs, urls } = page;
    // The files hold what the page shows, so they get the same choices.
    const query = exportQuery === undefined ? (typeof window === 'undefined' ? '' : window.location.search.replace(/^\?/, '')) : exportQuery;

    return (
        <AppLayout title={`${t(`analytics.tabs.${tab}`)} · ${farm.name}`}>
            <nav className="sf-crumbs text-sm text-stone-500">
                <Link href={farm.map_url ?? '/farms'} className="hover:underline">
                    <bdi>{farm.name}</bdi>
                </Link>
                <span className="mx-1">›</span>
                <span>{t('analytics.title')}</span>
            </nav>
            <nav aria-label={t('analytics.title')} className="mt-3 print:hidden">
                <ul className="flex flex-wrap gap-2">
                    {tabs.map((item) => (
                        <li key={item.key}>
                            <Link href={item.url} aria-current={item.key === tab ? 'page' : undefined} className={`${areaChipClass} ${item.key === tab ? 'sf-chip-on' : ''}`}>
                                {t(`analytics.tabs.${item.key}`)}
                                {!item.included && (
                                    <span role="img" aria-label={t('analytics.locked')}>
                                        🔒
                                    </span>
                                )}
                            </Link>
                        </li>
                    ))}
                </ul>
            </nav>
            <div className="mt-5 flex flex-wrap items-start justify-between gap-3">
                <div className="max-w-2xl">
                    <h1 className="text-2xl font-semibold">{t(`analytics.tabs.${tab}`)}</h1>
                    <p className="mt-1 text-sm text-stone-600">{intro}</p>
                </div>
                <div className="flex flex-wrap gap-2">
                    {actions}
                    {urls.export && query !== null && (
                        <>
                            <a href={`${urls.export}?format=pdf${query ? `&${query}` : ''}`} className={buttonClass()}>
                                {t('analytics.pdf')}
                            </a>
                            <a href={`${urls.export}?format=xlsx${query ? `&${query}` : ''}`} className={buttonClass()}>
                                {t('analytics.excel')}
                            </a>
                        </>
                    )}
                </div>
            </div>
            {page.problems.length > 0 && (
                <div className="mt-4 space-y-2">
                    {page.problems.map((problem) => (
                        <Alert key={problem}>{problem}</Alert>
                    ))}
                </div>
            )}
            {page.included ? <div className="mt-6 space-y-6">{children}</div> : <Locked what={t(`analytics.locked_about.${tab}`)} upgrade={urls.upgrade} />}
        </AppLayout>
    );
}

/** What the Advanced Analytics add-on would show here. */
export function Locked({ what, upgrade }: { what: string; upgrade: string | null }) {
    const { t } = useTranslation();
    return (
        <section className="mt-6 rounded-lg border border-dashed border-stone-300 bg-white p-6">
            <h2 className="font-semibold">
                <span aria-hidden="true">🔒 </span>
                {t('analytics.locked_title')}
            </h2>
            <p className="mt-2 max-w-2xl text-sm text-stone-700">{what}</p>
            {upgrade ? (
                <a href={upgrade} className={`mt-4 ${buttonClass('primary')}`}>
                    {t('analytics.locked_action')}
                </a>
            ) : (
                <p className="mt-3 text-sm text-stone-500">{t('analytics.locked_ask')}</p>
            )}
        </section>
    );
}

export function Card({ title, note, children, aside }: PropsWithChildren<{ title: string; note?: ReactNode; aside?: ReactNode }>) {
    return (
        <section className="rounded-lg border border-stone-200 bg-white p-4 sm:p-5">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <h2 className="font-semibold">{title}</h2>
                {aside}
            </div>
            {note && <p className="mt-1 text-sm text-stone-600">{note}</p>}
            <div className="mt-4">{children}</div>
        </section>
    );
}

export function Empty({ children }: PropsWithChildren) {
    return <p className="rounded-lg border border-dashed border-stone-300 p-6 text-center text-stone-600">{children}</p>;
}

export function Stat({ label, value, note }: { label: string; value: ReactNode; note?: ReactNode }) {
    return (
        <li className="rounded-lg border border-stone-200 bg-white p-4">
            <p className="text-sm text-stone-600">{label}</p>
            <p className="mt-1 text-xl font-semibold">{value}</p>
            {note && <p className="mt-1 text-xs text-stone-500">{note}</p>}
        </li>
    );
}

export interface Column<R> {
    label: string;
    cell: (row: R) => ReactNode;
}

/** Rows shown before asking for the rest: long tables are endless on a phone. */
const FIRST_ROWS = 10;

/** A table from a list of columns; the shared table turns each row into a card on phones. */
export function DataTable<R>({ columns, rows, rowKey }: { columns: Column<R>[]; rows: R[]; rowKey: (row: R, index: number) => string }) {
    const { t, locale } = useTranslation();
    const [all, setAll] = useState(false);
    // One or two more rows are shown rather than hidden behind a button.
    const cut = !all && rows.length > FIRST_ROWS + 2;
    return (
        <>
        <Table>
            <thead className="bg-stone-50 text-stone-500">
                <tr>
                    {columns.map((c) => (
                        <th key={c.label} className="px-3 py-2 text-start font-medium">
                            {c.label}
                        </th>
                    ))}
                </tr>
            </thead>
            <tbody className="divide-y divide-stone-100">
                {(cut ? rows.slice(0, FIRST_ROWS) : rows).map((row, i) => (
                    <tr key={rowKey(row, i)}>
                        {columns.map((c) => (
                            <td key={c.label} className="px-3 py-2 tabular-nums">
                                {c.cell(row)}
                            </td>
                        ))}
                    </tr>
                ))}
            </tbody>
        </Table>
        {cut && (
            <Button className="mt-3" onClick={() => setAll(true)}>
                {t('analytics.show_all', { count: formatNumber(rows.length, locale) })}
            </Button>
        )}
        </>
    );
}

import { Link } from '@inertiajs/react';
import type { PropsWithChildren, ReactNode } from 'react';
import AppLayout from '../../Layouts/AppLayout';
import { useTranslation } from '../../lib/i18n';
import { Alert } from '../ui';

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

const linkButton = 'inline-flex items-center justify-center rounded-md border border-stone-300 bg-white px-3 py-1.5 text-sm font-medium text-stone-800 hover:bg-stone-50';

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
            <nav className="text-sm text-stone-500">
                <Link href={farm.map_url ?? '/farms'} className="hover:underline">
                    <bdi>{farm.name}</bdi>
                </Link>
                <span className="mx-1">›</span>
                <span>{t('analytics.title')}</span>
            </nav>
            <nav aria-label={t('analytics.title')} className="-mx-4 mt-3 flex gap-1 overflow-x-auto border-b border-stone-200 px-4">
                {tabs.map((item) => (
                    <Link
                        key={item.key}
                        href={item.url}
                        aria-current={item.key === tab ? 'page' : undefined}
                        className={`shrink-0 whitespace-nowrap border-b-2 px-3 py-2 text-sm font-medium ${
                            item.key === tab ? 'border-green-700 text-green-800' : 'border-transparent text-stone-600 hover:border-stone-300 hover:text-stone-900'
                        }`}
                    >
                        {t(`analytics.tabs.${item.key}`)}
                        {!item.included && (
                            <span className="ms-1" role="img" aria-label={t('analytics.locked')}>
                                🔒
                            </span>
                        )}
                    </Link>
                ))}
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
                            <a href={`${urls.export}?format=pdf${query ? `&${query}` : ''}`} className={linkButton}>
                                {t('analytics.pdf')}
                            </a>
                            <a href={`${urls.export}?format=xlsx${query ? `&${query}` : ''}`} className={linkButton}>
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
                <a href={upgrade} className="mt-4 inline-flex rounded-md bg-green-700 px-3 py-1.5 text-sm font-medium text-white hover:bg-green-800">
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

/** A table on wide screens, one card for each row on phones. The first column names the row. */
export function DataTable<R>({ columns, rows, rowKey }: { columns: Column<R>[]; rows: R[]; rowKey: (row: R, index: number) => string }) {
    const [name, ...rest] = columns;
    if (!name) return null;
    return (
        <>
            <ul className="divide-y divide-stone-100 sm:hidden">
                {rows.map((row, i) => (
                    <li key={rowKey(row, i)} className="py-3">
                        <p className="font-medium">{name.cell(row)}</p>
                        <dl className="mt-1 grid grid-cols-2 gap-x-4 gap-y-1 text-sm">
                            {rest.map((c) => (
                                <div key={c.label}>
                                    <dt className="text-xs text-stone-500">{c.label}</dt>
                                    <dd>{c.cell(row)}</dd>
                                </div>
                            ))}
                        </dl>
                    </li>
                ))}
            </ul>
            <div className="hidden overflow-x-auto sm:block">
                <table className="w-full text-sm">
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
                        {rows.map((row, i) => (
                            <tr key={rowKey(row, i)}>
                                {columns.map((c) => (
                                    <td key={c.label} className="px-3 py-2 tabular-nums">
                                        {c.cell(row)}
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </>
    );
}

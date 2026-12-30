import { router } from '@inertiajs/react';
import AnalyticsPage, { Card, DataTable, Empty, Stat, type AnalyticsProps } from '../../Components/analytics/AnalyticsPage';
import BenchmarkCard, { type PeerBenchmark } from '../../Components/analytics/BenchmarkCard';
import { Columns, HBars } from '../../Components/analytics/charts';
import { buttonClass, SelectField } from '../../Components/ui';
import { formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';

interface Totals {
    kg: number;
    sold_kg: number;
    unpriced_kg: number;
    cost: number;
    revenue: number;
    profit: number;
    cost_per_kg: number | null;
    price_per_kg: number | null;
}

interface Data {
    currency: string;
    period_id: string | null;
    crop_id: string | null;
    periods: { id: string; name: string }[];
    crops: { id: string; name: string }[];
    totals: Totals;
    categories: { id: string; name: string; amount: number }[];
    crop_rows: (Totals & { name: string })[];
    rows: (Totals & { name: string; crop: string })[];
    trend: (Totals & { name: string; from: string })[];
    without_price: string[];
    unplaced: number;
    uncounted: string[];
    benchmark?: PeerBenchmark | null;
}

/** What each season cost, what a kg cost to grow and what was left after sales. */
export default function CostsPage(props: AnalyticsProps<Data>) {
    const { t, locale } = useTranslation();
    const { data } = props;
    const number = (value: number, digits = 0) => formatNumber(value, locale, digits);
    const money = (value: number | null, digits = 0) => (value === null ? t('common.none') : `\u2066${number(value, digits)}\u2069 ${data?.currency ?? ''}`);
    const go = (query: Record<string, string>) => router.get(window.location.pathname, { period: data?.period_id ?? '', crop: data?.crop_id ?? '', ...query }, { preserveScroll: true });
    const record = props.urls.costs && (
        <a href={props.urls.costs} className={buttonClass('primary')}>
            {t('analytics.costs.record')}
        </a>
    );

    if (!data || data.periods.length === 0) {
        return (
            <AnalyticsPage page={props} intro={t('analytics.costs.intro')} actions={record} exportQuery={null}>
                <Empty>{data && data.unplaced > 0 ? t('analytics.costs.unplaced', { amount: money(data.unplaced) }) : t('analytics.no_harvests')}</Empty>
            </AnalyticsPage>
        );
    }

    const missing = [
        ...(data.uncounted.length ? [t('analytics.costs.uncounted', { types: data.uncounted.join(t('analytics.list_separator')) })] : []),
        ...(data.without_price.length ? [t('analytics.costs.without_price', { items: data.without_price.join(t('analytics.list_separator')) })] : []),
        ...(data.totals.unpriced_kg > 0 ? [t('analytics.costs.unpriced_sales', { kg: number(data.totals.unpriced_kg) })] : []),
        ...(data.unplaced >= 1 ? [t('analytics.costs.unplaced', { amount: money(data.unplaced) })] : []),
    ];

    return (
        <AnalyticsPage page={props} intro={t('analytics.costs.intro')} actions={record}>
            <div className="grid gap-4 sm:max-w-lg sm:grid-cols-2">
                <SelectField label={t('analytics.season')} value={data.period_id ?? ''} onChange={(e) => go({ period: e.target.value })}>
                    {data.periods.map((p) => (
                        <option key={p.id} value={p.id}>
                            {p.name}
                        </option>
                    ))}
                </SelectField>
                <SelectField label={t('analytics.crop')} value={data.crop_id ?? ''} onChange={(e) => go({ crop: e.target.value })}>
                    <option value="">{t('analytics.all_crops')}</option>
                    {data.crops.map((c) => (
                        <option key={c.id} value={c.id}>
                            {c.name}
                        </option>
                    ))}
                </SelectField>
            </div>

            <ul className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <Stat label={t('analytics.costs.per_kg')} value={money(data.totals.cost_per_kg, 2)} note={data.totals.price_per_kg !== null ? t('analytics.costs.sold_at', { price: money(data.totals.price_per_kg, 2) }) : undefined} />
                <Stat label={t('analytics.costs.cost')} value={money(data.totals.cost)} />
                <Stat label={t('analytics.costs.revenue')} value={money(data.totals.revenue)} note={t('analytics.costs.sold', { sold: number(data.totals.sold_kg), kg: number(data.totals.kg) })} />
                <Stat label={t(data.totals.profit < 0 ? 'analytics.costs.loss' : 'analytics.costs.profit')} value={money(Math.abs(data.totals.profit))} />
            </ul>

            {missing.length > 0 && (
                <section className="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                    <h2 className="font-semibold text-amber-900">{t('analytics.costs.missing')}</h2>
                    <ul className="mt-1 list-disc space-y-1 ps-5">
                        {missing.map((m) => (
                            <li key={m}>{m}</li>
                        ))}
                    </ul>
                </section>
            )}

            <div className="grid gap-6 lg:grid-cols-2">
                <Card title={t('analytics.costs.by_type')}>
                    {data.categories.length === 0 ? (
                        <p className="text-sm text-stone-600">{t('analytics.costs.none')}</p>
                    ) : (
                        <HBars
                            rows={data.categories.map((c) => ({
                                key: c.id,
                                label: c.name,
                                value: c.amount,
                                display: money(c.amount),
                                tip: t('analytics.costs.share', { percent: number((c.amount / data.totals.cost) * 100) }),
                            }))}
                        />
                    )}
                </Card>
                <Card title={t('analytics.costs.trend')}>
                    <Columns label={t('analytics.costs.trend')} rows={data.trend.map((s) => ({ key: s.from + s.name, label: s.name, value: s.cost_per_kg, display: s.cost_per_kg === null ? '—' : number(s.cost_per_kg, s.cost_per_kg < 100 ? 1 : 0) }))} />
                    <p className="mt-2 text-xs text-stone-500">{t('analytics.costs.trend_note', { currency: data.currency })}</p>
                </Card>
            </div>

            <Card title={t('analytics.costs.by_area')}>
                <DataTable
                    rows={data.rows}
                    rowKey={(r, i) => `${r.name}${i}`}
                    columns={[
                        { label: t('analytics.area'), cell: (r) => <bdi>{r.name}</bdi> },
                        { label: t('analytics.crop'), cell: (r) => <bdi>{r.crop}</bdi> },
                        { label: t('analytics.harvested_kg'), cell: (r) => number(r.kg) },
                        { label: t('analytics.costs.cost'), cell: (r) => money(r.cost) },
                        { label: t('analytics.costs.per_kg'), cell: (r) => money(r.cost_per_kg, 2) },
                        { label: t('analytics.costs.revenue'), cell: (r) => money(r.revenue) },
                        { label: t('analytics.costs.profit'), cell: (r) => <span className={r.profit < 0 ? 'text-red-700' : ''}>{money(r.profit)}</span> },
                    ]}
                />
            </Card>
            <BenchmarkCard benchmark={data.benchmark} />
            <p className="text-sm text-stone-600">{t('analytics.costs.how')}</p>
        </AnalyticsPage>
    );
}

import { router } from '@inertiajs/react';
import AnalyticsPage, { Card, DataTable, Empty, type AnalyticsProps } from '../../Components/analytics/AnalyticsPage';
import BenchmarkCard, { type PeerBenchmark } from '../../Components/analytics/BenchmarkCard';
import { Columns, PlanMap, type Shape } from '../../Components/analytics/charts';
import { SelectField } from '../../Components/ui';
import { formatDate, formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';

interface Row {
    id: string;
    name: string;
    kg: number;
    harvests: number;
    trees: number | null;
    hectares: number | null;
    per_tree: number | null;
    per_ha: number | null;
    difference: number | null;
}

interface ForecastRow {
    name: string;
    basis: 'fruit' | 'seasons';
    so_far: number;
    fruit: number | null;
    counted_on: string | null;
    weight_g: number | null;
    kg: number;
    seasons: number | null;
    low: number | null;
    high: number | null;
}

interface Data {
    crop_id: string | null;
    period_id: string | null;
    per: 'tree' | 'ha';
    crops: { id: string; name: string }[];
    periods: { id: string; name: string }[];
    mean: number | null;
    in_progress: boolean;
    rows: Row[];
    shapes: Record<string, Shape>;
    trend: { name: string; kg: number; rate: number | null }[];
    forecast: { period: string; error: number | null; tested: number; rows: ForecastRow[] } | null;
    benchmark?: PeerBenchmark | null;
}

/** Below the farm's average is amber, above is green, about average stays pale; the number is always written too. */
function shade(difference: number | null): string {
    if (difference === null) return '#f5f5f4';
    if (difference <= -25) return '#f59e0b';
    if (difference <= -10) return '#fcd34d';
    if (difference < 10) return '#e7e5e4';
    return difference < 25 ? '#86efac' : '#22c55e';
}

export default function YieldPage(props: AnalyticsProps<Data>) {
    const { t, locale } = useTranslation();
    const { data } = props;
    const number = (value: number, digits = 0) => formatNumber(value, locale, digits);
    const signed = (value: number | null) => (value === null ? '—' : `\u2066${value > 0 ? '+' : ''}${number(value)}%\u2069`);

    if (!data || data.crops.length === 0) {
        return (
            <AnalyticsPage page={props} intro={t('analytics.yield.intro')} exportQuery={null}>
                <Empty>{t('analytics.no_harvests')}</Empty>
            </AnalyticsPage>
        );
    }

    const unit = t(data.per === 'tree' ? 'analytics.units.kg_tree' : 'analytics.units.kg_ha');
    const go = (query: Record<string, string>) => router.get(window.location.pathname, { crop: data.crop_id ?? '', ...query }, { preserveScroll: true });
    const shapes = data.rows.filter((r) => data.shapes[r.id]);

    return (
        <AnalyticsPage page={props} intro={t('analytics.yield.intro')}>
            <div className="grid gap-4 sm:max-w-lg sm:grid-cols-2">
                <SelectField label={t('analytics.crop')} value={data.crop_id ?? ''} onChange={(e) => router.get(window.location.pathname, { crop: e.target.value }, { preserveScroll: true })}>
                    {data.crops.map((c) => (
                        <option key={c.id} value={c.id}>
                            {c.name}
                        </option>
                    ))}
                </SelectField>
                <SelectField label={t('analytics.season')} value={data.period_id ?? ''} onChange={(e) => go({ period: e.target.value })}>
                    {data.periods.map((p) => (
                        <option key={p.id} value={p.id}>
                            {p.name}
                        </option>
                    ))}
                </SelectField>
            </div>
            {data.in_progress && <p className="text-sm text-stone-600">{t('analytics.in_progress')}</p>}

            {shapes.length > 1 && (
                <Card title={t('analytics.yield.map')} note={data.mean !== null ? t('analytics.yield.map_note', { mean: number(data.mean, 1), unit }) : undefined}>
                    <PlanMap
                        label={t('analytics.yield.map')}
                        areas={shapes.map((r) => ({
                            key: r.id,
                            name: r.name,
                            shape: data.shapes[r.id]!,
                            fill: shade(r.difference),
                            text: signed(r.difference),
                            tip: (
                                <>
                                    <bdi>{r.name}</bdi>: {number((data.per === 'tree' ? r.per_tree : r.per_ha) ?? 0, 1)} {unit}
                                </>
                            ),
                        }))}
                    />
                    <ul className="mt-3 flex flex-wrap justify-center gap-4 text-sm">
                        {([-30, 0, 30] as const).map((d) => (
                            <li key={d} className="flex items-center gap-1.5">
                                <span className="size-3 rounded-sm border border-stone-400" style={{ background: shade(d) }} />
                                {t(d < 0 ? 'analytics.yield.below' : d > 0 ? 'analytics.yield.above' : 'analytics.yield.about')}
                            </li>
                        ))}
                    </ul>
                </Card>
            )}

            <Card title={t('analytics.yield.areas')}>
                <DataTable
                    rows={data.rows}
                    rowKey={(r) => r.id}
                    columns={[
                        { label: t('analytics.area'), cell: (r) => <bdi>{r.name}</bdi> },
                        { label: t('analytics.harvested_kg'), cell: (r) => number(r.kg) },
                        { label: t('analytics.units.kg_tree'), cell: (r) => (r.per_tree === null ? '—' : number(r.per_tree, 1)) },
                        { label: t('analytics.units.kg_ha'), cell: (r) => (r.per_ha === null ? '—' : number(r.per_ha)) },
                        { label: t('analytics.yield.against_mean'), cell: (r) => <span className={r.difference !== null && r.difference <= -10 ? 'text-red-700' : ''}>{signed(r.difference)}</span> },
                    ]}
                />
            </Card>

            <div className="grid items-start gap-6 lg:grid-cols-2">
                <Card title={t('analytics.yield.trend')} note={unit}>
                    <Columns label={t('analytics.yield.trend')} rows={data.trend.map((s) => ({ key: s.name, label: s.name, value: s.rate, display: s.rate === null ? '—' : number(s.rate, s.rate < 100 ? 1 : 0) }))} />
                </Card>
                {data.forecast && (
                    <Card
                        title={t('analytics.yield.forecast', { season: data.forecast.period })}
                        note={data.forecast.rows.length ? (data.forecast.error !== null ? t('analytics.yield.error', { percent: number(data.forecast.error), count: number(data.forecast.tested) }) : t('analytics.yield.untested')) : undefined}
                    >
                        {data.forecast.rows.length === 0 ? (
                            <p className="text-sm text-stone-600">{t('analytics.yield.no_forecast')}</p>
                        ) : (
                            <ul className="divide-y divide-stone-100">
                                {data.forecast.rows.map((r, i) => (
                                    <li key={`${r.name}${i}`} className="py-2.5 first:pt-0 last:pb-0">
                                        <div className="flex items-baseline justify-between gap-3">
                                            <bdi className="font-medium">{r.name}</bdi>
                                            <span className="font-semibold tabular-nums">{t('harvest.kg', { value: number(r.kg) })}</span>
                                        </div>
                                        <p className="text-sm text-stone-600">
                                            {r.basis === 'fruit'
                                                ? t('analytics.yield.from_fruit', { fruit: number(r.fruit ?? 0), date: formatDate(r.counted_on ?? '', locale), weight: number(r.weight_g ?? 0) })
                                                : t('analytics.yield.from_seasons', { count: number(r.seasons ?? 0) })}
                                            {r.low !== null && r.high !== null && ` ${t('analytics.yield.between', { low: number(r.low), high: number(r.high) })}`}
                                        </p>
                                        {r.so_far > 0 && <p className="text-sm text-stone-600">{t('analytics.yield.so_far', { kg: number(r.so_far) })}</p>}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Card>
                )}
            </div>
            <BenchmarkCard benchmark={data.benchmark} />
        </AnalyticsPage>
    );
}

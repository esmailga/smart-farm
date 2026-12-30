import { router } from '@inertiajs/react';
import AnalyticsPage, { Card, DataTable, Empty, type AnalyticsProps } from '../../Components/analytics/AnalyticsPage';
import BenchmarkCard, { type PeerBenchmark } from '../../Components/analytics/BenchmarkCard';
import { Scatter } from '../../Components/analytics/charts';
import { SelectField } from '../../Components/ui';
import { formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';

interface Link {
    r: number | null;
    p: number | null;
    n: number;
}

type WeatherKey = 'rain' | 'gdd' | 'heat_days' | 'frost_nights' | 'chill_hours';

interface Data {
    crop_id: string | null;
    per: 'tree' | 'ha';
    crops: { id: string; name: string }[];
    shows: { weather: boolean; water: boolean; imagery: boolean };
    seasons: { name: string; from: string; rate: number | null; weather: Record<WeatherKey, number> | null }[];
    weather_links: (Link & { key: WeatherKey })[];
    measured_seasons: number;
    water: { name: string; period: string; m3: number; mm: number | null; kg_per_m3: number | null; unmeasured: number }[];
    imagery: (Link & { points: { name: string; period: string; ndvi: number; x: number; y: number }[] }) | null;
    benchmark?: PeerBenchmark | null;
}

const WEATHER: WeatherKey[] = ['rain', 'gdd', 'heat_days', 'frost_nights', 'chill_hours'];

export default function ConditionsPage(props: AnalyticsProps<Data>) {
    const { t, locale } = useTranslation();
    const { data } = props;
    const number = (value: number, digits = 0) => formatNumber(value, locale, digits);

    if (!data || data.crops.length === 0) {
        return (
            <AnalyticsPage page={props} intro={t('analytics.conditions.intro')} exportQuery={null}>
                <Empty>{t('analytics.no_harvests')}</Empty>
            </AnalyticsPage>
        );
    }

    const unit = t(data.per === 'tree' ? 'analytics.units.kg_tree' : 'analytics.units.kg_ha');
    /** In words: how strongly two things went together, and whether that could be chance. */
    const strength = (link: Link) => {
        if (link.r === null) return null;
        const size = Math.abs(link.r);
        if (link.p === null || link.p >= 0.05) return t('analytics.conditions.unclear', { count: number(link.n) });
        return t(`analytics.conditions.${size >= 0.7 ? 'strong' : 'some'}_${link.r > 0 ? 'more' : 'less'}`, { count: number(link.n) });
    };
    const linked = data.weather_links.filter((l) => l.r !== null);

    return (
        <AnalyticsPage page={props} intro={t('analytics.conditions.intro')}>
            <div className="sm:max-w-xs">
                <SelectField label={t('analytics.crop')} value={data.crop_id ?? ''} onChange={(e) => router.get(window.location.pathname, { crop: e.target.value }, { preserveScroll: true })}>
                    {data.crops.map((c) => (
                        <option key={c.id} value={c.id}>
                            {c.name}
                        </option>
                    ))}
                </SelectField>
            </div>

            {data.shows.weather && (
                <Card title={t('analytics.conditions.weather')} note={data.measured_seasons < 5 ? t('analytics.conditions.need_seasons', { count: number(data.measured_seasons) }) : undefined}>
                    <DataTable
                        rows={data.seasons}
                        rowKey={(s) => s.from + s.name}
                        columns={[
                            { label: t('analytics.season'), cell: (s) => <bdi>{s.name}</bdi> },
                            { label: unit, cell: (s) => (s.rate === null ? '—' : number(s.rate, 1)) },
                            ...WEATHER.map((key) => ({ label: t(`analytics.conditions.${key}`), cell: (s: Data['seasons'][number]) => (s.weather ? number(s.weather[key]) : '—') })),
                        ]}
                    />
                    {linked.length > 0 && (
                        <div className="mt-6 grid gap-6 border-t border-stone-100 pt-5 md:grid-cols-2 lg:grid-cols-3">
                            {linked.map((l) => (
                                <div key={l.key}>
                                    <Scatter
                                        xLabel={t(`analytics.conditions.${l.key}`)}
                                        yLabel={unit}
                                        number={(v) => number(v, Math.abs(v) < 10 ? 1 : 0)}
                                        points={data.seasons
                                            .filter((s) => s.weather && s.rate !== null)
                                            .map((s) => ({ key: s.from + s.name, x: s.weather![l.key], y: s.rate!, tip: <bdi>{`${s.name}: ${number(s.weather![l.key])} / ${number(s.rate!, 1)}`}</bdi> }))}
                                    />
                                    <p className="mt-1 text-sm text-stone-700">{strength(l)}</p>
                                </div>
                            ))}
                        </div>
                    )}
                </Card>
            )}

            {data.shows.water && (
                <Card title={t('analytics.conditions.water')} note={t('analytics.conditions.water_note')}>
                    {data.water.length === 0 ? (
                        <p className="text-sm text-stone-600">{t('analytics.conditions.no_water')}</p>
                    ) : (
                        <DataTable
                            rows={data.water}
                            rowKey={(w, i) => `${w.name}${w.period}${i}`}
                            columns={[
                                { label: t('analytics.area'), cell: (w) => <bdi>{w.name}</bdi> },
                                { label: t('analytics.season'), cell: (w) => <bdi>{w.period}</bdi> },
                                { label: t('analytics.measures.water_m3'), cell: (w) => number(w.m3) },
                                { label: t('analytics.conditions.mm'), cell: (w) => (w.mm === null ? '—' : number(w.mm)) },
                                {
                                    label: t('analytics.measures.kg_m3'),
                                    cell: (w) => (w.kg_per_m3 !== null ? number(w.kg_per_m3, 2) : w.unmeasured > 0 ? <span className="text-stone-500">{t('analytics.conditions.unmeasured', { count: number(w.unmeasured) })}</span> : '—'),
                                },
                            ]}
                        />
                    )}
                </Card>
            )}

            {data.imagery && (
                <Card title={t('analytics.conditions.imagery')} note={t('analytics.conditions.imagery_note')}>
                    {data.imagery.points.length < 3 ? (
                        <p className="text-sm text-stone-600">{t('analytics.conditions.no_imagery')}</p>
                    ) : (
                        <div className="max-w-md">
                            <Scatter
                                xLabel={t('analytics.conditions.ndvi_share')}
                                yLabel={t('analytics.conditions.yield_share')}
                                number={(v) => `${number(v)}%`}
                                points={data.imagery.points.map((p, i) => ({ key: `${p.name}${p.period}${i}`, x: p.x, y: p.y, tip: <bdi>{`${p.name}, ${p.period}: ${number(p.x)}% / ${number(p.y)}%`}</bdi> }))}
                            />
                            <p className="mt-1 text-sm text-stone-700">{strength(data.imagery) ?? t('analytics.conditions.few_points')}</p>
                        </div>
                    )}
                </Card>
            )}
            <BenchmarkCard benchmark={data.benchmark} />
            <p className="text-sm text-stone-600">{t('analytics.conditions.how')}</p>
        </AnalyticsPage>
    );
}

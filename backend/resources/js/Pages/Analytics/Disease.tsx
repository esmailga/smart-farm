import { Link, router } from '@inertiajs/react';
import { useMemo, useState, type FormEvent } from 'react';
import AnalyticsPage, { Card, choiceClass, DataTable, Empty, Locked, type AnalyticsProps } from '../../Components/analytics/AnalyticsPage';
import BenchmarkCard, { type PeerBenchmark } from '../../Components/analytics/BenchmarkCard';
import { Columns, INK, PlanMap, type MapDot, type Shape } from '../../Components/analytics/charts';
import { Button, SelectField, TextField } from '../../Components/ui';
import { formatDate, formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';

interface Data {
    from: string;
    to: string;
    distance: number;
    distances: number[];
    limit: number | null;
    conditions: string[];
    options: { id: string; name: string; cases: number }[];
    spread: { weeks: string[]; series: { id: string; name: string; cases: number[]; plants: number[]; total_plants: number }[] };
    map: {
        shapes: { name: string; geometry: Shape }[];
        sick: { id: string; tag: string; on: string; closed: string | null; at: [number, number]; url: string }[];
        risk: { id: string; tag: string; metres: number; at: [number, number]; url: string }[];
        risk_areas: { name: string; trees: number; nearest: number }[];
        area_cases: { name: string; reference: string; on: string; open: boolean }[];
    } | null;
    treatments: { condition: string; treatment: string | null; closed: number; recovered: number; lost: number; came_back: number; days: number; recent: number }[] | null;
    benchmark?: PeerBenchmark | null;
}

function SpreadMap({ map, weeks, distance }: { map: NonNullable<Data['map']>; weeks: string[]; distance: number }) {
    const { t, locale } = useTranslation();
    const [week, setWeek] = useState(Math.max(0, weeks.length - 1));
    const last = week === weeks.length - 1;
    const end = useMemo(() => {
        const day = new Date(`${weeks[week] ?? weeks[0]}T12:00:00Z`);
        day.setUTCDate(day.getUTCDate() + 6);
        return day.toISOString().slice(0, 10);
    }, [weeks, week]);

    const seen = map.sick.filter((p) => p.on <= end);
    const dots: MapDot[] = [
        // Trees at risk are worked out for today, so they are drawn on the last week only.
        ...(last ? map.risk.map((p): MapDot => ({ key: `r${p.id}`, at: p.at, color: INK.risk, size: 3, shape: 'diamond', tip: t('analytics.disease.near', { tag: p.tag, metres: formatNumber(p.metres, locale, 1) }) })) : []),
        ...seen.map((p, i): MapDot => {
            const healed = p.closed !== null && p.closed <= end;
            return {
                key: `s${p.id}${i}`,
                at: p.at,
                color: healed ? INK.other : INK.sick,
                size: 5,
                tip: `${t('analytics.disease.reported', { tag: p.tag, date: formatDate(p.on, locale) })}${healed ? ` ${t('analytics.disease.closed_on', { date: formatDate(p.closed!, locale) })}` : ''}`,
            };
        }),
    ];

    return (
        <>
            <label className="block text-sm">
                <span className="font-medium">{t('analytics.disease.until', { date: formatDate(end, locale) })}</span>
                <input type="range" dir="ltr" min={0} max={Math.max(0, weeks.length - 1)} value={week} onChange={(e) => setWeek(Number(e.target.value))} className="mt-2 h-8 w-full accent-green-700" />
            </label>
            <p className="mb-2 text-sm text-stone-600" aria-live="polite">
                {t('analytics.disease.trees_so_far', { count: formatNumber(new Set(seen.map((p) => p.id)).size, locale) })}
            </p>
            <PlanMap label={t('analytics.disease.map')} areas={map.shapes.map((s, i) => ({ key: `${s.name}${i}`, name: s.name, shape: s.geometry, fill: '#fafaf9' }))} dots={dots} />
            <ul className="mt-3 flex flex-wrap justify-center gap-4 text-sm">
                <li className="flex items-center gap-1.5">
                    <span className="size-3 rounded-full" style={{ background: INK.sick }} /> {t('analytics.disease.sick')}
                </li>
                <li className="flex items-center gap-1.5">
                    <span className="size-3 rounded-full" style={{ background: INK.other }} /> {t('analytics.disease.case_closed')}
                </li>
                <li className="flex items-center gap-1.5">
                    <span className="size-2.5 rotate-45" style={{ background: INK.risk }} /> {t('analytics.disease.at_risk', { metres: formatNumber(distance, locale) })}
                </li>
            </ul>
        </>
    );
}

export default function DiseasePage(props: AnalyticsProps<Data>) {
    const { t, locale } = useTranslation();
    const { data } = props;
    const [chosen, setChosen] = useState(data?.conditions ?? []);
    const [from, setFrom] = useState(data?.from ?? '');
    const [to, setTo] = useState(data?.to ?? '');
    const [distance, setDistance] = useState(String(data?.distance ?? 10));
    const number = (value: number) => formatNumber(value, locale);

    if (!data) {
        return (
            <AnalyticsPage page={props} intro={t('analytics.disease.intro')} exportQuery={null}>
                {null}
            </AnalyticsPage>
        );
    }
    const full = data.limit !== null && chosen.length >= data.limit;
    const submit = (event: FormEvent) => {
        event.preventDefault();
        router.get(window.location.pathname, { conditions: chosen, from, to, ...(props.advanced ? { distance } : {}) }, { preserveScroll: true, preserveState: false });
    };
    const map = data.map;

    return (
        <AnalyticsPage page={props} intro={t('analytics.disease.intro')}>
            <form onSubmit={submit} className="space-y-4 rounded-lg border border-stone-200 bg-white p-4 sm:p-5">
                <div className="grid gap-4 sm:grid-cols-3">
                    <TextField label={t('harvest.from')} type="date" value={from} max={to} onChange={(e) => setFrom(e.target.value)} />
                    <TextField label={t('harvest.to')} type="date" value={to} min={from} onChange={(e) => setTo(e.target.value)} />
                    {props.advanced && (
                        <SelectField label={t('analytics.disease.distance')} value={distance} onChange={(e) => setDistance(e.target.value)}>
                            {data.distances.map((d) => (
                                <option key={d} value={d}>
                                    {t('analytics.disease.metres', { count: number(d) })}
                                </option>
                            ))}
                        </SelectField>
                    )}
                </div>
                {data.options.length > 0 && (
                    <fieldset>
                        <legend className="text-sm font-medium text-stone-700">{t('analytics.disease.diseases')}</legend>
                        <div className="mt-1 flex flex-wrap gap-2">
                            {data.options.map((o) => {
                                const on = chosen.includes(o.id);
                                return (
                                    <label key={o.id} className={choiceClass(on, full && !on)}>
                                        <input type="checkbox" className="accent-green-700" checked={on} disabled={full && !on} onChange={() => setChosen(on ? chosen.filter((id) => id !== o.id) : [...chosen, o.id])} />
                                        <bdi>{o.name}</bdi> ({number(o.cases)})
                                    </label>
                                );
                            })}
                        </div>
                        {data.limit !== null && <p className="mt-1 text-xs text-stone-500">{t('analytics.limit.diseases', { count: number(data.limit) })}</p>}
                    </fieldset>
                )}
                <Button type="submit" variant="primary">
                    {t('analytics.show')}
                </Button>
            </form>

            {data.options.length === 0 ? (
                <Empty>{t('analytics.disease.no_cases')}</Empty>
            ) : (
                <>
                    {data.spread.series.map((s) => (
                        <Card key={s.id} title={s.name} note={t('analytics.disease.weekly', { cases: number(s.cases.reduce((a, b) => a + b, 0)), trees: number(s.total_plants) })}>
                            <Columns label={s.name} everyLabel={false} rows={data.spread.weeks.map((w, i) => ({ key: w, label: formatDate(w, locale), value: s.cases[i] ?? 0, display: number(s.cases[i] ?? 0) }))} />
                        </Card>
                    ))}
                    {map && map.sick.length > 0 && (
                        <Card title={t('analytics.disease.map')} note={t('analytics.disease.map_note')}>
                            <SpreadMap map={map} weeks={data.spread.weeks} distance={data.distance} />
                        </Card>
                    )}
                    {map && (
                        <Card title={t('analytics.disease.risk')} note={t('analytics.disease.risk_note', { metres: number(data.distance) })}>
                            {map.risk_areas.length === 0 ? (
                                <p className="text-sm text-stone-600">{t('analytics.disease.no_risk')}</p>
                            ) : (
                                <>
                                    <DataTable
                                        rows={map.risk_areas}
                                        rowKey={(a, i) => `${a.name}${i}`}
                                        columns={[
                                            { label: t('analytics.area'), cell: (a) => <bdi>{a.name}</bdi> },
                                            { label: t('analytics.disease.trees_at_risk'), cell: (a) => number(a.trees) },
                                            { label: t('analytics.disease.nearest'), cell: (a) => t('analytics.disease.metres', { count: formatNumber(a.nearest, locale, 1) }) },
                                        ]}
                                    />
                                    <details className="mt-3">
                                        <summary className="cursor-pointer text-sm font-medium text-green-800">{t('analytics.disease.list_trees')}</summary>
                                        <ul className="mt-2 flex flex-wrap gap-x-4 gap-y-2 text-sm">
                                            {map.risk.slice(0, 200).map((p) => (
                                                <li key={p.id}>
                                                    <Link href={p.url} className="sf-link">
                                                        <bdi>{p.tag}</bdi>
                                                    </Link>
                                                </li>
                                            ))}
                                        </ul>
                                        {map.risk.length > 200 && <p className="mt-2 text-xs text-stone-500">{t('analytics.disease.first_trees', { count: number(200) })}</p>}
                                    </details>
                                </>
                            )}
                            {map.area_cases.length > 0 && (
                                <p className="mt-3 text-sm text-stone-600">
                                    {t('analytics.disease.area_cases', { areas: [...new Set(map.area_cases.filter((c) => c.open).map((c) => c.name))].join(t('analytics.list_separator')) || t('common.none') })}
                                </p>
                            )}
                        </Card>
                    )}
                </>
            )}
            {data.treatments && (
                <Card title={t('analytics.disease.treatments')} note={t('analytics.disease.treatments_how', { days: 180 })}>
                    {data.treatments.length === 0 ? (
                        <p className="text-sm text-stone-600">{t('analytics.disease.no_closed')}</p>
                    ) : (
                        <DataTable
                            rows={data.treatments}
                            rowKey={(r, i) => `${r.condition}${i}`}
                            columns={[
                                { label: t('analytics.disease.disease'), cell: (r) => <bdi>{r.condition}</bdi> },
                                { label: t('analytics.disease.treatment'), cell: (r) => <bdi>{r.treatment ?? t('analytics.disease.no_treatment')}</bdi> },
                                { label: t('analytics.disease.closed'), cell: (r) => number(r.closed) },
                                { label: t('analytics.disease.recovered'), cell: (r) => number(r.recovered) },
                                { label: t('analytics.disease.lost'), cell: (r) => number(r.lost) },
                                {
                                    label: t('analytics.disease.came_back'),
                                    cell: (r) => (
                                        <>
                                            {number(r.came_back)}
                                            {r.recent > 0 && <span className="block text-xs text-stone-500">{t('analytics.disease.recent', { count: number(r.recent) })}</span>}
                                        </>
                                    ),
                                },
                                { label: t('analytics.disease.days'), cell: (r) => number(r.days) },
                            ]}
                        />
                    )}
                </Card>
            )}
            <BenchmarkCard benchmark={data.benchmark} />
            {!props.advanced && <Locked what={t('analytics.locked_about.disease')} upgrade={props.urls.upgrade} />}
        </AnalyticsPage>
    );
}

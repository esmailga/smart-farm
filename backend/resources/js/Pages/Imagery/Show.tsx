import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import IndexChart, { type IndexPoint } from '../../Components/imagery/IndexChart';
import Legend from '../../Components/imagery/Legend';
import type { IndexLegend, ImageryScene, VegetationIndex } from '../../Components/imagery/types';
import { Alert, Button } from '../../Components/ui';
import AppLayout from '../../Layouts/AppLayout';
import { formatDate, formatDateTime, formatNumber } from '../../lib/format';
import { http } from '../../lib/http';
import { useTranslation } from '../../lib/i18n';

interface Area {
    id: string;
    name: string;
    type_label: string;
    latest: { date: string; ndvi: number; change: number | null } | null;
    series: Partial<Record<VegetationIndex, IndexPoint[]>>;
}

interface ImageryAlertRow {
    id: string;
    area: string | null;
    land_unit_id: string;
    index: string;
    date: string;
    value: number;
    baseline: number;
    drop: number;
    case_url: string | null;
}

interface Props {
    farm: { id: string; name: string; map_url: string; imagery_url: string };
    enabled: boolean;
    has_areas: boolean;
    checked_at: string | null;
    index: VegetationIndex;
    indices: VegetationIndex[];
    legends: IndexLegend[];
    scenes: ImageryScene[];
    areas: Area[];
    alerts: ImageryAlertRow[];
    report: { index: string; months: string[]; areas: { id: string; name: string; type_label: string; months: Record<string, number | null>; scenes: number; average: number; lowest: number; highest: number }[] } | null;
    limits: { max_area_cloud: number; drop_pct: number };
    urls: { refresh: string | null };
}

/** Satellite imagery of a farm: vegetation index per area over time, drop alerts and a monthly table. */
export default function ImageryShow({ farm, enabled, has_areas, checked_at, index, indices, legends, scenes, areas, alerts, report, limits, urls }: Props) {
    const { t, locale } = useTranslation();
    const [queued, setQueued] = useState<string | null>(null);
    const num = (value: number | null | undefined, digits = 2) => (value === null || value === undefined ? t('common.none') : formatNumber(value, locale, digits));
    const monthLabel = (m: string) => new Intl.DateTimeFormat(`${locale}-u-nu-latn`, { month: 'short', year: '2-digit' }).format(new Date(`${m}-15T12:00:00`));
    const legend = legends.find((l) => l.index === index);
    const colourOf = (value: number | null) => {
        if (value === null || !legend) return undefined;
        const stops = [...legend.stops].sort((a, b) => a[0] - b[0]);
        return (stops.find(([v]) => value <= v) ?? stops[stops.length - 1])?.[1];
    };

    const refresh = async () => {
        if (!urls.refresh) return;
        const { message } = await http.post<{ message: string }>(urls.refresh, {});
        setQueued(message);
    };

    return (
        <AppLayout title={t('imagery.title', { farm: farm.name })}>
            <nav className="sf-crumbs text-sm text-stone-500">
                <Link href={farm.map_url} className="hover:underline">
                    <bdi>{farm.name}</bdi>
                </Link>
            </nav>
            <div className="mt-2 flex flex-wrap items-center justify-between gap-3">
                <h1 className="text-2xl font-semibold">{t('imagery.heading')}</h1>
                {urls.refresh && <Button onClick={refresh}>{t('imagery.refresh')}</Button>}
            </div>
            <p className="mt-1 max-w-3xl text-sm text-stone-600">{t('imagery.intro', { cloud: limits.max_area_cloud })}</p>
            {queued && (
                <div className="mt-3">
                    <Alert tone="success">{queued}</Alert>
                </div>
            )}

            {!enabled ? (
                <p className="mt-6 rounded-lg border border-dashed border-stone-300 p-6 text-center text-stone-600">{t('imagery.not_enabled')}</p>
            ) : !has_areas ? (
                <p className="mt-6 rounded-lg border border-dashed border-stone-300 p-6 text-center text-stone-600">{t('imagery.no_areas')}</p>
            ) : scenes.length === 0 ? (
                <p className="mt-6 rounded-lg border border-dashed border-stone-300 p-6 text-center text-stone-600">{checked_at ? t('imagery.none_clear') : t('imagery.first_run')}</p>
            ) : (
                <>
                    <p className="mt-2 text-xs text-stone-500">
                        {t('imagery.summary', { count: formatNumber(scenes.length, locale), last: formatDate(scenes[0]!.date, locale) })}
                        {checked_at && ` · ${t('imagery.checked_at', { time: formatDateTime(checked_at, locale) })}`}
                    </p>

                    {alerts.length > 0 && (
                        <section className="mt-6">
                            <h2 className="text-lg font-semibold">{t('imagery.alerts_heading')}</h2>
                            <p className="text-sm text-stone-600">{t('imagery.alerts_intro', { pct: limits.drop_pct })}</p>
                            <ul className="mt-2 space-y-2">
                                {alerts.map((a) => (
                                    <li key={a.id} className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm">
                                        <span>
                                            <bdi className="font-medium">{a.area}</bdi>:{' '}
                                            {t('imagery.alert_line', { index: a.index.toUpperCase(), value: num(a.value), baseline: num(a.baseline), drop: num(a.drop, 0), date: formatDate(a.date, locale) })}
                                        </span>
                                        {a.case_url && (
                                            <Link href={a.case_url} className="rounded-md border border-red-300 bg-white sf-tap px-3 py-1.5 font-medium text-red-700 hover:bg-red-50">
                                                {t('imagery.open_case')}
                                            </Link>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}

                    <div className="mt-6 flex flex-wrap items-end justify-between gap-4">
                        <div role="radiogroup" aria-label={t('imagery.index')} className="flex overflow-hidden rounded-md border border-stone-300 text-sm">
                            {indices.map((option) => (
                                <button
                                    key={option}
                                    type="button"
                                    role="radio"
                                    aria-checked={index === option}
                                    onClick={() => router.get(farm.imagery_url, { index: option }, { preserveScroll: true, preserveState: true })}
                                    className={`px-3 py-1.5 ${index === option ? 'bg-green-700 text-white' : 'bg-white hover:bg-stone-50'}`}
                                >
                                    {option.toUpperCase()}
                                </button>
                            ))}
                        </div>
                        {legend && (
                            <div className="w-72">
                                <Legend legend={legend} />
                            </div>
                        )}
                    </div>
                    <p className="mt-2 text-sm text-stone-600">{t(`imagery.about.${index}`)}</p>

                    <h2 className="mt-6 text-lg font-semibold">{t('imagery.areas_heading')}</h2>
                    <ul className="mt-2 grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                        {areas.map((area) => (
                            <li key={area.id} className="rounded-lg border border-stone-200 bg-white p-4">
                                <div className="flex items-baseline justify-between gap-2">
                                    <div>
                                        <bdi className="font-medium">{area.name}</bdi>
                                        <span className="ms-2 text-xs text-stone-500">{area.type_label}</span>
                                    </div>
                                    {area.latest && (
                                        <div className="flex items-baseline gap-2 text-sm" dir="ltr">
                                            <span className="font-semibold">NDVI {num(area.latest.ndvi)}</span>
                                            {area.latest.change !== null && Math.abs(area.latest.change) >= 0.005 && (
                                                <span className={`text-xs ${area.latest.change < 0 ? 'text-red-700' : 'text-green-700'}`} title={t('imagery.change_hint')}>
                                                    {area.latest.change > 0 ? '+' : '−'}
                                                    {num(Math.abs(area.latest.change))}
                                                </span>
                                            )}
                                        </div>
                                    )}
                                </div>
                                <div className="mt-2">
                                    <IndexChart points={area.series[index] ?? []} label={`${area.name} ${index.toUpperCase()}`} />
                                </div>
                            </li>
                        ))}
                    </ul>
                    <p className="mt-2 text-xs text-stone-500">{t('imagery.chart_note')}</p>

                    {report && report.areas.length > 0 && (
                        <>
                            <h2 className="mt-8 text-lg font-semibold">{t('imagery.monthly_heading', { index: index.toUpperCase() })}</h2>
                            <div className="mt-2 overflow-x-auto rounded-lg border border-stone-200 bg-white">
                                <table className="w-full text-sm">
                                    <thead className="bg-stone-50 text-stone-500">
                                        <tr>
                                            <th className="px-3 py-2 text-start font-medium">{t('imagery.area')}</th>
                                            {report.months.map((m) => (
                                                <th key={m} className="px-2 py-2 text-center font-medium whitespace-nowrap">
                                                    {monthLabel(m)}
                                                </th>
                                            ))}
                                            <th className="px-3 py-2 text-start font-medium">{t('imagery.average')}</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-stone-100">
                                        {report.areas.map((a) => (
                                            <tr key={a.id}>
                                                <td className="px-3 py-2 whitespace-nowrap">
                                                    <bdi>{a.name}</bdi>
                                                </td>
                                                {report.months.map((m) => {
                                                    const value = a.months[m] ?? null;
                                                    const colour = colourOf(value);
                                                    return (
                                                        <td key={m} className="px-1 py-1 text-center">
                                                            {value === null ? (
                                                                <span className="text-stone-300">–</span>
                                                            ) : (
                                                                <span className="inline-block min-w-11 rounded px-1 py-0.5 text-xs font-medium" style={{ backgroundColor: colour, color: value > 0.6 ? 'white' : '#1c1917' }}>
                                                                    {num(value)}
                                                                </span>
                                                            )}
                                                        </td>
                                                    );
                                                })}
                                                <td className="px-3 py-2">{num(a.average)}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </>
                    )}
                </>
            )}
        </AppLayout>
    );
}

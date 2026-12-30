import { router } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import AnalyticsPage, { Card, choiceClass, DataTable, Empty, Locked, type AnalyticsProps } from '../../Components/analytics/AnalyticsPage';
import BenchmarkCard, { type PeerBenchmark } from '../../Components/analytics/BenchmarkCard';
import { DotCompare, Scatter } from '../../Components/analytics/charts';
import { Button, SelectField } from '../../Components/ui';
import { formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';

interface Area {
    name: string;
    value: number;
    given: boolean;
    amount: number | null;
    trees: number[];
}

interface Result {
    id: string;
    name: string;
    problem: string | null;
    mixed_with: string | null;
    difference: number | null;
    percent: number | null;
    few: boolean;
    low: number | null;
    high: number | null;
    p: number | null;
    confidence: 'clear' | 'chance' | 'few' | null;
    dose: { unit: string; slope: number; p: number | null; n: number } | null;
    seasons: { id: string; name: string; with: number | null; without: number | null; with_n: number; without_n: number; areas: Area[] }[];
}

interface Named {
    id: string;
    name: string;
}

interface Data {
    limits: { products: number | null; seasons: number | null; levels: boolean; advanced: boolean };
    options: { crops: Named[]; crop_id: string | null; periods: (Named & { allowed: boolean })[]; items: Named[]; areas: Named[] };
    comparison: {
        metric: string;
        level: string;
        per: 'tree' | 'ha' | null;
        per_options: string[];
        items: string[];
        periods: string[];
        controls: string[];
        higher_is_better: boolean;
        in_progress: boolean;
        skipped: string[];
        results: Result[];
    };
    unit: string;
    sentences: string[];
    benchmark?: PeerBenchmark | null;
}

function Checks({ legend, hint, options, chosen, onChange, locked }: { legend: string; hint?: string; options: Named[]; chosen: string[]; onChange: (ids: string[]) => void; locked?: (id: string) => boolean }) {
    return (
        <fieldset>
            <legend className="text-sm font-medium text-stone-700">{legend}</legend>
            <div className="mt-1 flex flex-wrap gap-2">
                {options.map((o) => {
                    const off = locked?.(o.id) ?? false;
                    const on = chosen.includes(o.id);
                    return (
                        <label key={o.id} className={choiceClass(on, off)}>
                            <input type="checkbox" className="accent-green-700" checked={on} disabled={off} onChange={() => onChange(on ? chosen.filter((id) => id !== o.id) : [...chosen, o.id])} />
                            <bdi>{o.name}</bdi>
                            {off && <span aria-hidden="true">🔒</span>}
                        </label>
                    );
                })}
            </div>
            {hint && <p className="mt-1 text-xs text-stone-500">{hint}</p>}
        </fieldset>
    );
}

/** Areas that got a fertilizer against areas that did not, in the same seasons. */
export default function FertilizerPage(props: AnalyticsProps<Data>) {
    const { t, locale } = useTranslation();
    const { data } = props;
    const [items, setItems] = useState(data?.comparison.items ?? []);
    const [periods, setPeriods] = useState(data?.comparison.periods ?? []);
    const [metric, setMetric] = useState(data?.comparison.metric ?? 'yield');
    const [level, setLevel] = useState(data?.comparison.level ?? 'area');
    const [per, setPer] = useState(data?.comparison.per ?? '');
    const [controls, setControls] = useState(data?.comparison.controls ?? []);
    const number = (value: number) => formatNumber(value, locale, Math.abs(value) < 10 ? 2 : Math.abs(value) < 1000 ? 1 : 0);

    if (!data || data.options.crops.length === 0) {
        return (
            <AnalyticsPage page={props} intro={t('analytics.fertilizer.intro')} exportQuery={null}>
                <Empty>{t('analytics.no_harvests')}</Empty>
            </AnalyticsPage>
        );
    }

    const { limits, options, comparison } = data;
    const full = limits.products !== null && items.length >= limits.products;
    const open = (query: Record<string, string | string[]>) => router.get(window.location.pathname, query, { preserveScroll: true, preserveState: false });
    const submit = (event: FormEvent) => {
        event.preventDefault();
        open({
            crop: options.crop_id ?? '',
            items,
            periods,
            ...(limits.advanced ? { metric, controls } : {}),
            ...(limits.levels ? { level } : {}),
            ...(per && metric === 'yield' ? { per } : {}),
        });
    };

    return (
        <AnalyticsPage page={props} intro={t('analytics.fertilizer.intro')}>
            <form onSubmit={submit} className="space-y-4 rounded-lg border border-stone-200 bg-white p-4 sm:p-5">
                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <SelectField label={t('analytics.crop')} value={options.crop_id ?? ''} onChange={(e) => open({ crop: e.target.value })}>
                        {options.crops.map((c) => (
                            <option key={c.id} value={c.id}>
                                {c.name}
                            </option>
                        ))}
                    </SelectField>
                    {limits.advanced && (
                        <SelectField label={t('analytics.fertilizer.measure')} value={metric} onChange={(e) => setMetric(e.target.value)}>
                            {['yield', 'health', 'fruit', 'growth'].map((m) => (
                                <option key={m} value={m}>
                                    {t(`analytics.fertilizer.metric.${m}`)}
                                </option>
                            ))}
                        </SelectField>
                    )}
                    {limits.levels && (
                        <SelectField label={t('analytics.fertilizer.level')} value={level} onChange={(e) => setLevel(e.target.value)}>
                            {['area', 'row', 'tree']
                                .filter((l) => l !== 'tree' || metric === 'yield')
                                .map((l) => (
                                    <option key={l} value={l}>
                                        {t(`analytics.fertilizer.levels.${l}`)}
                                    </option>
                                ))}
                        </SelectField>
                    )}
                    {metric === 'yield' && level !== 'tree' && comparison.per_options.length > 1 && (
                        <SelectField label={t('analytics.fertilizer.per')} value={per} onChange={(e) => setPer(e.target.value as 'tree' | 'ha')}>
                            <option value="tree">{t('analytics.units.kg_tree')}</option>
                            <option value="ha">{t('analytics.units.kg_ha')}</option>
                        </SelectField>
                    )}
                </div>
                {options.items.length > 0 && (
                    <Checks
                        legend={t('analytics.fertilizer.products')}
                        hint={limits.products !== null ? t('analytics.limit.products', { count: limits.products }) : undefined}
                        options={options.items}
                        chosen={items}
                        onChange={setItems}
                        locked={(id) => full && !items.includes(id)}
                    />
                )}
                <Checks
                    legend={t('analytics.fertilizer.seasons')}
                    hint={limits.seasons !== null && options.periods.some((p) => !p.allowed) ? t('analytics.limit.seasons', { count: limits.seasons }) : undefined}
                    options={options.periods}
                    chosen={periods}
                    onChange={setPeriods}
                    locked={(id) => !options.periods.find((p) => p.id === id)?.allowed}
                />
                {limits.advanced && options.areas.length > 2 && (
                    <details open={controls.length > 0}>
                        <summary className="cursor-pointer text-sm font-medium text-green-800">{t('analytics.fertilizer.controls')}</summary>
                        <div className="mt-2">
                            <Checks legend={t('analytics.fertilizer.controls_pick')} hint={t('analytics.fertilizer.controls_help')} options={options.areas} chosen={controls} onChange={setControls} />
                        </div>
                    </details>
                )}
                <Button type="submit" variant="primary" disabled={items.length === 0 || periods.length === 0}>
                    {t('analytics.show')}
                </Button>
            </form>

            {options.items.length === 0 && <Empty>{t('analytics.fertilizer.none_given')}</Empty>}
            {comparison.in_progress && <p className="text-sm text-stone-600">{t('analytics.in_progress')}</p>}

            {comparison.results.map((r, i) => (
                <Card key={r.id} title={r.name} note={data.sentences[i]}>
                    {r.problem !== 'not_given' && (
                        <>
                            {r.mixed_with && r.problem === null && <p className="mb-4 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">{t('analytics.fertilizer.mixed', { other: r.mixed_with })}</p>}
                            {!limits.advanced && r.few && <p className="mb-4 text-sm text-stone-600">{t('analytics.fertilizer.few_areas')}</p>}
                            {r.low !== null && r.high !== null && r.confidence !== 'few' && (
                                <p className="mb-4 text-sm text-stone-700">
                                    {t('analytics.fertilizer.range', { low: `\u2066${number(r.low)}\u2069`, high: `\u2066${number(r.high)}\u2069`, unit: data.unit })}
                                    {r.p !== null && ` ${t('analytics.fertilizer.p', { p: r.p < 0.001 ? '< 0.001' : formatNumber(r.p, locale, 3) })}`}
                                </p>
                            )}
                            <p className="mb-2 text-sm text-stone-600">{t('analytics.fertilizer.chart', { unit: data.unit })}</p>
                            <DotCompare
                                names={{ with: t('analytics.fertilizer.with'), without: t('analytics.fertilizer.without') }}
                                number={number}
                                rows={r.seasons.map((s) => ({
                                    key: s.id,
                                    label: s.name,
                                    withMean: s.with,
                                    withoutMean: s.without,
                                    // By tree: every tree is a dot, while the averages stay those of the areas.
                                    dots: s.areas.flatMap((a) =>
                                        (comparison.level === 'tree' ? a.trees : [a.value]).map((value) => ({
                                            name: a.name,
                                            value,
                                            given: a.given,
                                            tip: (
                                                <>
                                                    <bdi>{a.name}</bdi>: {number(value)} {data.unit}
                                                    {a.amount !== null && r.dose && (
                                                        <>
                                                            <br />
                                                            {t('analytics.fertilizer.amount')}: {number(a.amount)} {t(`analytics.units.${r.dose.unit}`)}
                                                        </>
                                                    )}
                                                </>
                                            ),
                                        })),
                                    ),
                                }))}
                            />
                            {comparison.level === 'tree' && <p className="mt-3 text-xs text-stone-500">{t('analytics.fertilizer.tree_note')}</p>}
                            {r.dose && (
                                <div className="mt-6 grid gap-4 border-t border-stone-100 pt-4 md:grid-cols-2">
                                    <div>
                                        <h3 className="text-sm font-semibold">{t('analytics.fertilizer.dose_title')}</h3>
                                        <p className="mt-1 text-sm text-stone-700">
                                            {t(r.dose.slope >= 0 ? 'analytics.fertilizer.dose_more' : 'analytics.fertilizer.dose_less', {
                                                value: number(Math.abs(r.dose.slope)),
                                                unit: data.unit,
                                                amount: t(`analytics.units.one_${r.dose.unit}`),
                                            })}{' '}
                                            {r.dose.p === null || r.dose.n < 6 ? t('analytics.fertilizer.confidence.few') : r.dose.p < 0.05 ? t('analytics.fertilizer.confidence.clear') : t('analytics.fertilizer.confidence.chance')}
                                        </p>
                                    </div>
                                    <Scatter
                                        xLabel={`${t('analytics.fertilizer.amount')} (${t(`analytics.units.${r.dose.unit}`)})`}
                                        yLabel={data.unit}
                                        number={number}
                                        points={r.seasons.flatMap((s) =>
                                            s.areas
                                                .filter((a) => a.given && a.amount !== null)
                                                .map((a, n) => ({ key: `${s.id}${a.name}${n}`, x: a.amount ?? 0, y: a.value, tip: <bdi>{`${a.name}, ${s.name}: ${number(a.amount ?? 0)} / ${number(a.value)}`}</bdi> })),
                                        )}
                                    />
                                </div>
                            )}
                            <details className="mt-4">
                                <summary className="cursor-pointer text-sm font-medium text-green-800">{t('analytics.table')}</summary>
                                <div className="mt-2">
                                    <DataTable
                                        rows={r.seasons.flatMap((s) => s.areas.map((a) => ({ ...a, season: s.name })))}
                                        rowKey={(row, n) => `${row.season}${row.name}${n}`}
                                        columns={[
                                            { label: t('analytics.area'), cell: (row) => <bdi>{row.name}</bdi> },
                                            { label: t('analytics.season'), cell: (row) => <bdi>{row.season}</bdi> },
                                            { label: r.name, cell: (row) => (row.given ? t('analytics.fertilizer.with') : t('analytics.fertilizer.without')) },
                                            { label: data.unit, cell: (row) => number(row.value) },
                                        ]}
                                    />
                                </div>
                            </details>
                        </>
                    )}
                </Card>
            ))}
            {comparison.skipped.length > 0 && <p className="text-sm text-stone-600">{t('analytics.fertilizer.skipped', { areas: comparison.skipped.join(t('analytics.list_separator')) })}</p>}
            <BenchmarkCard benchmark={data.benchmark} />
            <p className="text-sm text-stone-600">{t('analytics.fertilizer.how')}</p>
            {!limits.advanced && <Locked what={t('analytics.locked_about.fertilizer')} upgrade={props.urls.upgrade} />}
        </AnalyticsPage>
    );
}

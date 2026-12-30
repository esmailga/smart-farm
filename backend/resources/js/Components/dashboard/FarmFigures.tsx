import { Link } from '@inertiajs/react';
import type { PropsWithChildren, ReactNode } from 'react';
import { formatDate, formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';
import { useOnPanel, useShared } from '../../lib/shared';
import type { FarmPageLink } from '../../types';
import BenchmarkCard, { type PeerBenchmark } from '../analytics/BenchmarkCard';
import { Columns, HBars, INK, PairBars, Spark, SplitBar } from '../analytics/charts';
import { Card, DataTable } from '../analytics/parts';
import { SelectField } from '../ui';

export interface Scope {
    id: string;
    name: string;
    farms: { id: string; name: string }[];
}

export interface Chosen {
    organization: string;
    farm: string | null;
}

interface Counted {
    /** The farms these figures come from, and whether some of the chosen ones are left out. */
    farms: string[];
    partial: boolean;
}

interface TaskCounts {
    open: number;
    late: number;
    days: number;
    due: number;
    on_time: number;
    done_late: number;
    not_done: number;
}

export interface Figures {
    currency: string;
    blocks: {
        harvest?: Counted & {
            season: { name: string; from: string } | null;
            kg: number;
            kg_before: number;
            crops: { id: string; name: string; kg: number; kg_before: number }[];
            months: { month: string; label: string; kg: number }[];
        };
        tasks?: Counted & TaskCounts;
        health?: Counted & { open: number; plants: number; severities: { id: string; label: string; color: string; count: number }[] };
        plants?: Counted & { living: number; healthy: number; under_treatment: number };
        money?: Counted & {
            cost: number;
            sales: number;
            profit: number;
            cost_per_kg: number | null;
            price_per_kg: number | null;
            categories: { id: string; name: string; amount: number }[];
            unpriced_kg: number;
            without_price: string[];
            unplaced: number;
            uncounted: string[];
            url: string | null;
        };
        crops?: Counted & {
            rows: { id: string; name: string; per: 'tree' | 'ha'; kg: number; rate: number | null; last_kg: number; last_rate: number | null; forecast: number | null; covered: number; areas: number }[];
            url: string | null;
        };
        satellite?: Counted & {
            rows: { farm: string; url: string; on: string | null; value: number | null; before: number | null; before_on: string | null; weak: number | null; weak_m2: number | null; history: { on: string; value: number }[] }[];
        };
        fruit?: Counted & { rows: { id: string; name: string; fruit: number; trees: number; from: string; to: string }[] };
        doctor?: Counted & { due: number; late: number; days: number; closed: number; days_to_close: number | null; outcomes: { id: string; label: string; count: number }[] };
        engineer?: Counted & { plans: number; fertilizing: TaskCounts; watering: TaskCounts };
    };
    benchmark?: PeerBenchmark | null;
    stock: { count: number; watched: number; items: { name: string; left: number; unit: string }[] } | null;
    plans: {
        farm: string;
        state: string;
        state_label: string;
        package: string | null;
        addons: string[];
        ends_on: string | null;
        plants: { limit: number | null; used: number };
        photos_mb: { limit: number | null; used: number };
    }[];
    missing: { name: string; farms: string[] }[];
    urls: { billing: string | null; stock: string | null };
}

/** What owners and managers see first: the farms' figures from every package, then those of each add-on they have. */
export default function FarmFigures({
    scopes,
    chosen,
    data,
    links,
    busy,
    onChoose,
}: {
    scopes: Scope[];
    chosen: Chosen;
    data: Figures | null;
    links: FarmPageLink[];
    /** Another choice is being loaded. */
    busy: boolean;
    onChoose: (kind: 'organization' | 'farm', id: string) => void;
}) {
    const { t } = useTranslation();
    const several = scopes.length > 1 || (scopes[0]?.farms.length ?? 0) > 1;
    const choose = (value: string) => {
        const [kind, id] = value.split(':');
        if (id && (kind === 'organization' || kind === 'farm')) onChoose(kind, id);
    };

    return (
        <section className="mt-6" aria-busy={busy || !data}>
            <div className="flex flex-wrap items-end justify-between gap-3">
                <h2 className="text-lg font-medium">{t('dashboard.figures.title')}</h2>
                {several && (
                    <div className="w-full sm:w-72">
                        <SelectField label={t('dashboard.figures.show')} value={chosen.farm ? `farm:${chosen.farm}` : `organization:${chosen.organization}`} onChange={(e) => choose(e.target.value)}>
                            {scopes.map((s) => (
                                <optgroup key={s.id} label={s.name}>
                                    {s.farms.length > 1 && <option value={`organization:${s.id}`}>{t('dashboard.figures.all_farms', { count: s.farms.length })}</option>}
                                    {s.farms.map((f) => (
                                        <option key={f.id} value={`farm:${f.id}`}>
                                            {f.name}
                                        </option>
                                    ))}
                                </optgroup>
                            ))}
                        </SelectField>
                    </div>
                )}
            </div>
            {data ? (
                <div className={busy ? 'opacity-50 transition-opacity' : ''}>
                    <Blocks data={data} links={links} />
                </div>
            ) : (
                <div role="status" className="mt-3 grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <span className="sr-only">{t('dashboard.figures.loading')}</span>
                    {[0, 1, 2, 3].map((i) => (
                        <div key={i} aria-hidden="true" className="h-28 animate-pulse rounded-lg bg-stone-200" />
                    ))}
                </div>
            )}
        </section>
    );
}

function Blocks({ data, links }: { data: Figures; links: FarmPageLink[] }) {
    const { t, locale } = useTranslation();
    const { harvest, tasks, health, plants, money, crops, satellite, fruit, doctor, engineer } = data.blocks;
    const number = (value: number, digits = 0) => formatNumber(value, locale, digits);
    const kg = (value: number) => t('dashboard.figures.kg', { value: number(value, value < 100 ? 1 : 0) });
    const amount = (value: number | null) => (value === null ? t('common.none') : `\u2066${number(value)}\u2069 ${data.currency}`);
    const list = (names: string[]) => names.join(t('analytics.list_separator'));
    const percent = (part: number, whole: number) => {
        const share = whole > 0 ? (part / whole) * 100 : 0;
        // A few sick plants among thousands must not read as "100% healthy".
        return part < whole && share >= 99.5 ? number(Math.min(share, 99.9), 1) : number(share);
    };
    const link = (key: FarmPageLink['key']) => links.find((l) => l.key === key)?.url ?? null;
    const note = (block: Counted, text?: string, join = ' ') => [text, block.partial ? t('dashboard.figures.only_farms', { farms: list(block.farms) }) : null].filter(Boolean).join(join) || undefined;

    const change = harvest && harvest.kg_before > 0 ? ((harvest.kg - harvest.kg_before) / harvest.kg_before) * 100 : null;
    const compared =
        harvest && change !== null
            ? Math.round(change) === 0
                ? t('dashboard.figures.harvest_same', { before: kg(harvest.kg_before) })
                : t(change > 0 ? 'dashboard.figures.harvest_more' : 'dashboard.figures.harvest_less', { percent: number(Math.abs(change)), before: kg(harvest.kg_before) })
            : t('dashboard.figures.harvest_no_before');
    const inTonnes = !!harvest && Math.max(...harvest.months.map((m) => m.kg)) >= 1000;
    const missingMoney = money
        ? [
              ...(money.uncounted.length ? [t('analytics.costs.uncounted', { types: list(money.uncounted) })] : []),
              ...(money.without_price.length ? [t('analytics.costs.without_price', { items: list(money.without_price) })] : []),
              ...(money.unpriced_kg > 0 ? [t('analytics.costs.unpriced_sales', { kg: number(money.unpriced_kg) })] : []),
              ...(money.unplaced >= 1 ? [t('analytics.costs.unplaced', { amount: amount(money.unplaced) })] : []),
          ]
        : [];

    return (
        <>
            <ul className="mt-3 grid grid-cols-2 gap-3 lg:grid-cols-4">
                {harvest && <Tile area="harvest" label={t('dashboard.figures.harvest')} value={kg(harvest.kg)} note={note(harvest, compared, ' · ')} />}
                {tasks && <Tile area="tasks" label={t('dashboard.figures.open_tasks')} value={number(tasks.open)} note={note(tasks, t('dashboard.figures.late', { count: number(tasks.late) }), ' · ')} warn={tasks.late > 0} />}
                {health && <Tile area="health" label={t('dashboard.figures.open_cases')} value={number(health.open)} note={note(health, t('dashboard.figures.affected', { count: number(health.plants) }), ' · ')} />}
                {plants && (
                    <Tile
                        area="crops"
                        label={t('dashboard.figures.living')}
                        value={number(plants.living)}
                        note={note(plants, plants.living > 0 ? t('dashboard.figures.healthy', { count: number(plants.healthy), percent: percent(plants.healthy, plants.living) }) : undefined, ' · ')}
                    />
                )}
            </ul>

            {/* Cards differ a lot in height, so they flow down two columns instead of sitting in rows. */}
            <div className="mt-3 gap-3 *:break-inside-avoid *:not-first:mt-3 lg:columns-2 lg:*:mt-0! lg:*:mb-3">
                {harvest && (
                    <Card title={t('dashboard.figures.by_month')} note={note(harvest, t(inTonnes ? 'dashboard.figures.by_month_tonnes' : 'dashboard.figures.by_month_kg'))} aside={<Open url={link('harvests')} />}>
                        {harvest.months.some((m) => m.kg > 0) ? (
                            <Columns
                                label={t('dashboard.figures.by_month')}
                                everyLabel={false}
                                rows={harvest.months.map((m) => ({ key: m.month, label: m.label, value: m.kg, display: inTonnes ? number(m.kg / 1000, 1) : number(m.kg), tip: `${m.label}: ${kg(m.kg)}` }))}
                            />
                        ) : (
                            <None>{t('dashboard.figures.no_harvest_year')}</None>
                        )}
                    </Card>
                )}
                {harvest && (
                    <Card
                        title={t('dashboard.figures.by_crop')}
                        note={note(harvest, harvest.season ? t('dashboard.figures.season_from', { season: harvest.season.name, date: formatDate(harvest.season.from, locale) }) : t('dashboard.figures.own_seasons'))}
                    >
                        {harvest.crops.length > 0 ? (
                            <PairBars
                                names={[t('dashboard.figures.this_season'), t('dashboard.figures.same_days')]}
                                rows={harvest.crops.map((c) => ({ key: c.id, label: c.name, now: c.kg, before: c.kg_before, display: [kg(c.kg), kg(c.kg_before)] }))}
                            />
                        ) : (
                            <None>{t('dashboard.figures.no_harvest_season')}</None>
                        )}
                    </Card>
                )}
                {tasks && (
                    <Card title={t('dashboard.figures.on_time_title')} note={note(tasks, t('dashboard.figures.due_before', { days: tasks.days, count: number(tasks.due) }))}>
                        <TaskSplit counts={tasks} />
                    </Card>
                )}
                {health && (
                    <Card title={t('dashboard.figures.by_severity')} note={note(health)} aside={<Open url={link('cases')} />}>
                        {health.open > 0 ? (
                            <SplitBar number={number} parts={health.severities.map((s) => ({ key: s.id, label: s.label, value: s.count, color: s.color }))} />
                        ) : (
                            <None>{t('dashboard.figures.no_cases')}</None>
                        )}
                    </Card>
                )}

                {money && (
                    <Card title={t('dashboard.figures.money')} note={note(money, t('dashboard.figures.so_far'))} aside={<Open url={money.url} />}>
                        {money.cost > 0 || money.sales > 0 ? (
                            <>
                                <Facts
                                    rows={[
                                        [t('analytics.costs.revenue'), amount(money.sales)],
                                        [t('analytics.costs.cost'), amount(money.cost)],
                                        [t(money.profit < 0 ? 'analytics.costs.loss' : 'analytics.costs.profit'), amount(Math.abs(money.profit))],
                                        [t('analytics.costs.per_kg'), amount(money.cost_per_kg)],
                                    ]}
                                />
                                {money.categories.length > 0 && (
                                    <div className="mt-5">
                                        <h3 className="mb-3 text-sm font-medium">{t('analytics.costs.by_type')}</h3>
                                        <HBars rows={money.categories.map((c) => ({ key: c.id, label: c.name, value: c.amount, display: amount(c.amount), tip: `${c.name}: ${t('analytics.costs.share', { percent: percent(c.amount, money.cost) })}` }))} />
                                    </div>
                                )}
                            </>
                        ) : (
                            <None>{t('dashboard.figures.no_money')}</None>
                        )}
                        {missingMoney.length > 0 && (
                            <ul className="mt-4 space-y-1 border-t border-stone-200 pt-3 text-xs text-stone-600">
                                {missingMoney.map((text) => (
                                    <li key={text}>{text}</li>
                                ))}
                            </ul>
                        )}
                    </Card>
                )}
                {crops && (
                    <Card title={t('dashboard.figures.yield')} note={note(crops, t('dashboard.figures.yield_note'))} aside={<Open url={crops.url} />}>
                        {crops.rows.length > 0 ? (
                            <ul className="divide-y divide-stone-200">
                                {crops.rows.map((c) => {
                                    const unit = t(c.per === 'tree' ? 'analytics.units.kg_tree' : 'analytics.units.kg_ha');
                                    const rate = (value: number | null) => (value === null ? t('common.none') : `${number(value, 1)} ${unit}`);
                                    return (
                                        <li key={c.id} className="py-4 first:pt-0 last:pb-0">
                                            <p className="mb-2 font-medium">
                                                <bdi>{c.name}</bdi>
                                            </p>
                                            <Facts
                                                rows={[
                                                    [t('dashboard.figures.yield_now'), rate(c.rate)],
                                                    [t('dashboard.figures.yield_last'), rate(c.last_rate)],
                                                    [t('dashboard.figures.picked'), kg(c.kg)],
                                                    [
                                                        t('dashboard.figures.expected'),
                                                        c.forecast === null ? t('common.none') : kg(c.forecast),
                                                        c.forecast !== null && c.covered < c.areas ? t('dashboard.figures.areas_covered', { count: c.covered, all: c.areas }) : undefined,
                                                    ],
                                                ]}
                                            />
                                        </li>
                                    );
                                })}
                            </ul>
                        ) : (
                            <None>{t('dashboard.figures.no_yield')}</None>
                        )}
                    </Card>
                )}
                {satellite && (
                    <Card title={t('dashboard.figures.greenness')} note={note(satellite, t('dashboard.figures.greenness_note'))}>
                        <ul className="divide-y divide-stone-200">
                            {satellite.rows.map((s) => {
                                const moved = s.value !== null && s.before !== null ? s.value - s.before : null;
                                return (
                                    <li key={s.url} className="py-4 first:pt-0 last:pb-0">
                                        <div className="flex flex-wrap items-baseline justify-between gap-x-3">
                                            <bdi className="font-medium">{s.farm}</bdi>
                                            <Open url={s.url} />
                                        </div>
                                        {s.value === null || s.on === null ? (
                                            <p className="mt-1 text-sm text-stone-600">{t('dashboard.figures.no_images')}</p>
                                        ) : (
                                            <div className="mt-1 grid items-center gap-x-4 gap-y-2 sm:grid-cols-2">
                                                <div>
                                                    <p className="text-xl font-semibold tabular-nums">{number(s.value, 2)}</p>
                                                    <p className="text-xs text-stone-600">{t('dashboard.figures.image_of', { date: formatDate(s.on, locale) })}</p>
                                                    {moved !== null && s.before_on !== null && (
                                                        <p className="mt-1 text-sm">
                                                            {Math.abs(moved) < 0.005
                                                                ? t('dashboard.figures.unchanged', { date: formatDate(s.before_on, locale) })
                                                                : t(moved > 0 ? 'dashboard.figures.greener' : 'dashboard.figures.less_green', { value: number(Math.abs(moved), 2), date: formatDate(s.before_on, locale) })}
                                                        </p>
                                                    )}
                                                    <p className="mt-1 text-sm">
                                                        {s.weak === null
                                                            ? t('dashboard.figures.weak_unchecked')
                                                            : s.weak === 0
                                                              ? t('dashboard.figures.weak_none')
                                                              : t('dashboard.figures.weak', { count: number(s.weak), m2: number(s.weak_m2 ?? 0) })}
                                                    </p>
                                                </div>
                                                {s.history.length > 1 && (
                                                    <Spark
                                                        label={`${t('dashboard.figures.greenness')} · ${s.farm}`}
                                                        color={INK.high}
                                                        points={s.history.map((h) => ({ key: h.on, at: Date.parse(h.on), value: h.value, tip: `${formatDate(h.on, locale)}: ${number(h.value, 2)}` }))}
                                                    />
                                                )}
                                            </div>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                    </Card>
                )}
                {fruit && (
                    <Card title={t('dashboard.figures.fruit')} note={note(fruit, t('dashboard.figures.fruit_note'))} aside={<Open url={link('fruit')} />}>
                        {fruit.rows.length > 0 ? (
                            <ul className="space-y-3">
                                {fruit.rows.map((f) => (
                                    <li key={f.id} className="flex flex-wrap items-baseline justify-between gap-x-3">
                                        <bdi>{f.name}</bdi>
                                        <span className="text-xl font-semibold tabular-nums">{number(f.fruit)}</span>
                                        <span className="w-full text-xs text-stone-600">
                                            {f.from === f.to
                                                ? t('dashboard.figures.counted_on', { trees: number(f.trees), date: formatDate(f.to, locale) })
                                                : t('dashboard.figures.counted_between', { trees: number(f.trees), from: formatDate(f.from, locale), to: formatDate(f.to, locale) })}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        ) : (
                            <None>{t('dashboard.figures.no_fruit')}</None>
                        )}
                    </Card>
                )}
                {doctor && (
                    <Card title={t('dashboard.figures.doctor')} note={note(doctor)} aside={<Open url={link('cases')} />}>
                        <Facts
                            rows={[
                                [t('dashboard.figures.treatments_due'), number(doctor.due)],
                                [t('dashboard.figures.treatments_late'), number(doctor.late)],
                            ]}
                        />
                        <h3 className="mb-3 mt-5 text-sm font-medium">{t('dashboard.figures.closed', { days: doctor.days, count: number(doctor.closed) })}</h3>
                        {doctor.closed > 0 ? (
                            <>
                                <HBars rows={doctor.outcomes.map((o) => ({ key: o.id, label: o.label, value: o.count, display: number(o.count) }))} />
                                {doctor.days_to_close !== null && <p className="mt-3 text-sm text-stone-600">{t('dashboard.figures.days_to_close', { days: number(doctor.days_to_close, 1) })}</p>}
                            </>
                        ) : (
                            <None>{t('dashboard.figures.none_closed')}</None>
                        )}
                    </Card>
                )}
                {engineer && (
                    <Card title={t('dashboard.figures.engineer')} note={note(engineer)}>
                        <Facts rows={[[t('dashboard.figures.plans_waiting'), number(engineer.plans)]]} />
                        {(
                            [
                                ['dashboard.figures.fertilizing', engineer.fertilizing],
                                ['dashboard.figures.watering', engineer.watering],
                            ] as const
                        ).map(([title, counts]) => (
                            <div key={title} className="mt-5">
                                <h3 className="text-sm font-medium">{t(title)}</h3>
                                <p className="mb-2 text-xs text-stone-600">{t('dashboard.figures.due_before', { days: counts.days, count: number(counts.due) })}</p>
                                <TaskSplit counts={counts} />
                            </div>
                        ))}
                    </Card>
                )}
                {data.stock && (
                    <Card title={t('dashboard.figures.stock')} note={t('dashboard.figures.stock_note')} aside={<Open url={data.urls.stock} outside />}>
                        {data.stock.count > 0 ? (
                            <>
                                <ul className="divide-y divide-stone-100 text-sm">
                                    {data.stock.items.map((item) => (
                                        <li key={item.name} className="flex justify-between gap-3 py-2">
                                            <bdi>{item.name}</bdi>
                                            <span className="shrink-0 tabular-nums">{t('dashboard.figures.left', { amount: `\u2066${number(item.left, 2)}\u2069 ${item.unit}` })}</span>
                                        </li>
                                    ))}
                                </ul>
                                {data.stock.count > data.stock.items.length && <p className="mt-2 text-sm text-stone-600">{t('dashboard.figures.stock_more', { count: number(data.stock.count - data.stock.items.length) })}</p>}
                            </>
                        ) : (
                            <None>{t(data.stock.watched > 0 ? 'dashboard.figures.stock_enough' : 'dashboard.figures.stock_unwatched')}</None>
                        )}
                    </Card>
                )}
            </div>

            {data.benchmark && (
                <div className="mt-3">
                    <BenchmarkCard benchmark={data.benchmark} />
                </div>
            )}

            <div className="mt-3">
                <Card title={t('dashboard.figures.plan')} aside={<Open url={data.urls.billing} outside />}>
                    <DataTable
                        rows={data.plans}
                        rowKey={(p) => p.farm}
                        columns={[
                            { label: t('analytics.farm'), cell: (p) => <bdi>{p.farm}</bdi> },
                            { label: t('dashboard.figures.package'), cell: (p) => (p.package ? `${p.package} · ${p.state_label}` : p.state_label) },
                            { label: t('dashboard.figures.addons'), cell: (p) => (p.addons.length ? list(p.addons) : t('common.none')) },
                            { label: t('dashboard.figures.ends'), cell: (p) => (p.ends_on ? formatDate(p.ends_on, locale) : t('common.none')) },
                            { label: t('dashboard.figures.plants'), cell: (p) => <Use {...p.plants} number={number} /> },
                            { label: t('dashboard.figures.photos'), cell: (p) => <Use {...p.photos_mb} number={(v) => number(v, 1)} /> },
                        ]}
                    />
                </Card>
            </div>
            {data.urls.billing && data.missing.length > 0 && (
                <p className="mt-3 text-sm text-stone-600">
                    {t('dashboard.figures.more_addons', {
                        names: list(data.missing.map((m) => (m.farms.length < data.plans.length ? `${m.name} (${list(m.farms)})` : m.name))),
                    })}{' '}
                    <a href={data.urls.billing} className="font-medium text-green-800 underline">
                        {t('dashboard.figures.see_addons')}
                    </a>
                </p>
            )}
        </>
    );
}

function Tile({ area, label, value, note, warn = false }: { area: string; label: string; value: string; note?: string; warn?: boolean }) {
    const { areaColors } = useShared();
    return (
        <li className="rounded-lg border border-s-4 border-stone-200 bg-white p-3 sm:p-4" style={{ borderInlineStartColor: areaColors[area] }}>
            <p className="text-sm text-stone-600">{label}</p>
            <p className="mt-1 text-xl font-semibold tabular-nums sm:text-2xl">{value}</p>
            {note && <p className={`mt-1 text-xs ${warn ? 'font-medium text-red-700' : 'text-stone-600'}`}>{note}</p>}
        </li>
    );
}

/** A few named numbers side by side, inside a card. */
function Facts({ rows }: { rows: [string, ReactNode, string?][] }) {
    return (
        <dl className="grid grid-cols-2 gap-x-4 gap-y-3">
            {rows.map(([label, value, note]) => (
                <div key={label}>
                    <dt className="text-sm text-stone-600">{label}</dt>
                    <dd className="font-semibold tabular-nums">{value}</dd>
                    {note && <dd className="text-xs text-stone-600">{note}</dd>}
                </div>
            ))}
        </dl>
    );
}

/** How the tasks whose day has passed went. */
function TaskSplit({ counts }: { counts: TaskCounts }) {
    const { t, locale } = useTranslation();
    if (counts.due === 0) return <None>{t('dashboard.figures.none_due')}</None>;
    return (
        <SplitBar
            number={(value) => formatNumber(value, locale)}
            parts={[
                { key: 'on_time', label: t('dashboard.figures.on_time'), value: counts.on_time, color: INK.high },
                { key: 'done_late', label: t('dashboard.figures.done_late'), value: counts.done_late, color: INK.risk },
                { key: 'not_done', label: t('dashboard.figures.not_done'), value: counts.not_done, color: INK.sick },
            ]}
        />
    );
}

/** What is used of a limit; without a limit just what is used. */
function Use({ limit, used, number }: { limit: number | null; used: number; number: (value: number) => string }) {
    const { t } = useTranslation();
    if (limit === null) return <>{number(used)}</>;
    return <span className={used >= limit * 0.9 ? 'font-medium text-red-700' : ''}>{t('dashboard.figures.of_limit', { used: number(used), limit: number(limit) })}</span>;
}

/** `outside`: the page is not one of the web app's own. */
function Open({ url, outside = false }: { url: string | null; outside?: boolean }) {
    const { t } = useTranslation();
    const onPanel = useOnPanel();
    if (!url) return null;
    const look = 'text-sm font-medium text-green-800 hover:underline';
    return outside || onPanel ? (
        <a href={url} className={look}>
            {t('dashboard.figures.open')}
        </a>
    ) : (
        <Link href={url} className={look}>
            {t('dashboard.figures.open')}
        </Link>
    );
}

function None({ children }: PropsWithChildren) {
    return <p className="text-sm text-stone-600">{children}</p>;
}

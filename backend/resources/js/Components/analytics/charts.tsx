import { useEffect, useRef, useState, type ReactNode } from 'react';

/** Colours of the charts: with a fertilizer (or the only series), without it, and below or above the average. */
export const INK = { main: '#1d4ed8', other: '#a8a29e', grid: '#e7e5e4', text: '#57534e', low: '#b45309', high: '#15803d', sick: '#dc2626', risk: '#d97706' };

interface Tip {
    x: number;
    y: number;
    text: ReactNode;
}

/** A small label next to the mark under the pointer, or the one reached with the keyboard or a tap. */
function useTip() {
    const box = useRef<HTMLDivElement>(null);
    const [tip, setTip] = useState<Tip | null>(null);
    const show = (text: ReactNode) => (event: { currentTarget: Element }) => {
        const area = box.current?.getBoundingClientRect();
        const mark = event.currentTarget.getBoundingClientRect();
        if (area) setTip({ x: Math.max(70, Math.min(area.width - 70, mark.left + mark.width / 2 - area.left)), y: mark.top - area.top, text });
    };
    const mark = (text: ReactNode) => ({ onMouseEnter: show(text), onFocus: show(text), onClick: show(text), onMouseLeave: () => setTip(null), onBlur: () => setTip(null), tabIndex: 0 });
    const node = tip && (
        <div role="status" className="pointer-events-none absolute z-10 w-max max-w-56 -translate-x-1/2 -translate-y-full rounded-md bg-stone-900 px-2 py-1 text-xs text-white shadow" style={{ left: tip.x, top: tip.y - 6 }}>
            {tip.text}
        </div>
    );
    return { box, mark, node };
}

/** Amounts compared by length, longest first or in the order given. */
export function HBars({ rows, color = INK.main }: { rows: { key: string; label: string; value: number; display: string; tip?: ReactNode }[]; color?: string }) {
    const { box, mark, node } = useTip();
    const max = Math.max(...rows.map((r) => r.value), 0);
    return (
        <div ref={box} className="relative space-y-3">
            {rows.map((r) => (
                <div key={r.key} {...mark(r.tip ?? `${r.label}: ${r.display}`)} className="rounded outline-offset-4">
                    <div className="flex items-baseline justify-between gap-3 text-sm">
                        <bdi className="min-w-0 truncate">{r.label}</bdi>
                        <span className="shrink-0 font-medium tabular-nums">{r.display}</span>
                    </div>
                    <div className="mt-1 h-2.5 rounded-e bg-stone-100">
                        <div className="h-full rounded-e" style={{ width: `${max > 0 ? Math.max(0.5, (Math.max(0, r.value) / max) * 100) : 0}%`, background: color }} />
                    </div>
                </div>
            ))}
            {node}
        </div>
    );
}

/** One value for each season or week, oldest at the left. */
export function Columns({ rows, label, color = INK.main, everyLabel = true }: { rows: { key: string; label: string; value: number | null; display: string; tip?: string }[]; label: string; color?: string; everyLabel?: boolean }) {
    const { box, mark, node } = useTip();
    const max = Math.max(...rows.map((r) => r.value ?? 0), 0);
    const step = everyLabel ? 1 : Math.ceil(rows.length / 4);
    return (
        <div ref={box} className="relative" dir="ltr" role="group" aria-label={label}>
            <div className="flex h-36 items-end gap-0.5 border-b border-stone-300">
                {rows.map((r) => (
                    <div key={r.key} {...mark(<bdi>{r.tip ?? `${r.label}: ${r.display}`}</bdi>)} className="flex h-full min-w-0 flex-1 flex-col items-center justify-end">
                        {(everyLabel || (!!r.value && rows.length <= 30)) && <span className="mb-1 text-xs font-medium tabular-nums">{r.display}</span>}
                        <div className="w-full max-w-6 rounded-t" style={{ height: `${max > 0 ? ((r.value ?? 0) / max) * 80 : 0}%`, background: color }} />
                    </div>
                ))}
            </div>
            <div className="mt-1 flex gap-0.5 text-xs text-stone-600">
                {rows.map((r, i) => (
                    <div key={r.key} className={everyLabel ? 'min-w-0 flex-1 text-center' : 'flex min-w-0 flex-1 justify-start'}>
                        {i % step === 0 && <bdi className={everyLabel ? 'block truncate' : 'shrink-0 whitespace-nowrap'}>{r.label}</bdi>}
                    </div>
                ))}
            </div>
            {node}
        </div>
    );
}

export interface DotRow {
    key: string;
    label: string;
    dots: { name: string; value: number; given: boolean; tip: ReactNode }[];
    withMean: number | null;
    withoutMean: number | null;
}

/** Each area as a dot, with the average of both groups marked: one line with, one line without. */
export function DotCompare({ rows, names, number }: { rows: DotRow[]; names: { with: string; without: string }; number: (value: number) => string }) {
    const { box, mark, node } = useTip();
    const values = rows.flatMap((r) => r.dots.map((d) => d.value));
    const max = Math.max(...values, 0) * 1.05 || 1;
    const at = (v: number) => `${(v / max) * 100}%`;
    return (
        <div ref={box} className="relative">
            <ul className="mb-3 flex flex-wrap gap-4 text-sm">
                <li className="flex items-center gap-1.5">
                    <span className="size-3 rounded-full" style={{ background: INK.main }} /> {names.with}
                </li>
                <li className="flex items-center gap-1.5">
                    <span className="size-3 rounded-full border-2 bg-white" style={{ borderColor: '#78716c' }} /> {names.without}
                </li>
            </ul>
            <div className="space-y-5">
                {rows.map((row) => (
                    <div key={row.key}>
                        <p className="text-sm font-medium">
                            <bdi>{row.label}</bdi>
                        </p>
                        {[true, false].map((given) => {
                            const mean = given ? row.withMean : row.withoutMean;
                            return (
                                <div key={String(given)} className="mt-1 flex items-center gap-3">
                                    <div dir="ltr" className="relative h-7 flex-1 border-b border-stone-200">
                                        {row.dots
                                            .filter((d) => d.given === given)
                                            .map((d, i) => (
                                                <button
                                                    key={`${d.name}${i}`}
                                                    type="button"
                                                    {...mark(d.tip)}
                                                    aria-label={`${d.name}: ${number(d.value)}`}
                                                    className="absolute top-1/2 size-3.5 -translate-x-1/2 -translate-y-1/2 rounded-full ring-2 ring-white"
                                                    style={{ left: at(d.value), ...(given ? { background: INK.main } : { background: '#fff', border: '2px solid #78716c' }) }}
                                                />
                                            ))}
                                        {mean !== null && <span aria-hidden="true" className="absolute top-0 h-full w-0.5 bg-stone-900" style={{ left: at(mean) }} />}
                                    </div>
                                    <span className="w-20 shrink-0 text-end text-sm font-medium tabular-nums">{mean !== null ? number(mean) : '—'}</span>
                                </div>
                            );
                        })}
                    </div>
                ))}
            </div>
            {node}
        </div>
    );
}

export interface ScatterPoint {
    key: string;
    x: number;
    y: number;
    tip: ReactNode;
}

/** Two measures of the same areas or seasons against each other. */
export function Scatter({ points, xLabel, yLabel, number, zero = true }: { points: ScatterPoint[]; xLabel: string; yLabel: string; number: (value: number) => string; zero?: boolean }) {
    const { box, mark, node } = useTip();
    const W = 320;
    const H = 200;
    const pad = { l: 44, r: 12, t: 10, b: 34 };
    const range = (values: number[]) => {
        const lo = Math.min(...values);
        const hi = Math.max(...values);
        const gap = (hi - lo || Math.abs(hi) || 1) * 0.1;
        return [zero ? Math.max(0, lo - gap) : lo - gap, hi + gap] as const;
    };
    const [x0, x1] = range(points.map((p) => p.x));
    const [y0, y1] = range(points.map((p) => p.y));
    const px = (v: number) => pad.l + ((v - x0) / (x1 - x0)) * (W - pad.l - pad.r);
    const py = (v: number) => H - pad.b - ((v - y0) / (y1 - y0)) * (H - pad.t - pad.b);
    return (
        <div ref={box} className="relative">
            <p className="text-xs text-stone-600">{yLabel}</p>
            <svg viewBox={`0 0 ${W} ${H}`} className="w-full" role="group" aria-label={`${yLabel} / ${xLabel}`} style={{ direction: 'ltr' }}>
                {[y0, (y0 + y1) / 2, y1].map((v) => (
                    <g key={v}>
                        <line x1={pad.l} x2={W - pad.r} y1={py(v)} y2={py(v)} stroke={INK.grid} />
                        <text x={pad.l - 5} y={py(v) + 3} textAnchor="end" fontSize="10" fill={INK.text}>
                            {number(v)}
                        </text>
                    </g>
                ))}
                {[x0, (x0 + x1) / 2, x1].map((v, i) => (
                    <text key={v} x={px(v)} y={H - pad.b + 14} textAnchor={i === 0 ? 'start' : i === 2 ? 'end' : 'middle'} fontSize="10" fill={INK.text}>
                        {number(v)}
                    </text>
                ))}
                {points.map((p) => (
                    <g key={p.key} {...mark(p.tip)} role="img">
                        <circle cx={px(p.x)} cy={py(p.y)} r="10" fill="transparent" />
                        <circle cx={px(p.x)} cy={py(p.y)} r="5" fill={INK.main} stroke="#fff" strokeWidth="2" />
                    </g>
                ))}
            </svg>
            <p className="-mt-3 text-center text-xs text-stone-600">{xLabel}</p>
            {node}
        </div>
    );
}

type Position = [number, number];
export type Shape = { type: 'Polygon'; coordinates: Position[][] } | { type: 'MultiPolygon'; coordinates: Position[][][] };

export interface MapDot {
    key: string;
    at: Position;
    color: string;
    size: number;
    shape?: 'circle' | 'diamond';
    tip: ReactNode;
}

/** Areas and trees drawn to scale without a background map, so it also works on slow connections. */
export function PlanMap({ areas, dots = [], label }: { areas: { key: string; name: string; shape: Shape; fill: string; text?: string; tip?: ReactNode }[]; dots?: MapDot[]; label: string }) {
    const { box, mark, node } = useTip();
    const [room, setRoom] = useState(0);
    useEffect(() => {
        if (!box.current) return;
        const watch = new ResizeObserver(([entry]) => setRoom(entry?.contentRect.width ?? 0));
        watch.observe(box.current);
        return () => watch.disconnect();
    }, [box]);
    const rings = (s: Shape): Position[][] => (s.type === 'Polygon' ? s.coordinates : s.coordinates.flat());
    const all = [...areas.flatMap((a) => rings(a.shape).flat()), ...dots.map((d) => d.at)];
    if (all.length === 0) return null;
    const lon = all.map((p) => p[0]);
    const lat = all.map((p) => p[1]);
    const west = Math.min(...lon);
    const north = Math.max(...lat);
    // A degree of longitude is shorter than one of latitude away from the equator.
    const squeeze = Math.cos((((Math.min(...lat) + north) / 2) * Math.PI) / 180);
    const wide = (Math.max(...lon) - west) * squeeze || 1e-5;
    const high = north - Math.min(...lat) || 1e-5;
    const scale = Math.min(560 / wide, 380 / high);
    const pad = 14;
    const W = wide * scale + pad * 2;
    const H = high * scale + pad * 2;
    const xy = ([x, y]: Position): Position => [pad + (x - west) * squeeze * scale, pad + (north - y) * scale];
    const path = (s: Shape) => rings(s).map((r) => `M${r.map((p) => xy(p).map((n) => n.toFixed(1)).join(',')).join('L')}Z`).join('');
    const middle = (s: Shape): Position => {
        const ring = (rings(s)[0] ?? []).slice(0, -1).map(xy);
        return [ring.reduce((sum, p) => sum + p[0], 0) / (ring.length || 1), ring.reduce((sum, p) => sum + p[1], 0) / (ring.length || 1)];
    };
    // The drawing shrinks on a phone; its writing keeps its size.
    const grow = room > 0 ? Math.max(1, W / room) : 1;
    // Names only where they fit; the tip has them all.
    const fits = (s: Shape, text: string, size: number) => {
        const across = (rings(s)[0] ?? []).map((p) => xy(p)[0]);
        return Math.max(...across) - Math.min(...across) > text.length * size * grow * 0.55;
    };
    return (
        <div ref={box} className="relative">
            <svg viewBox={`0 0 ${W.toFixed(0)} ${H.toFixed(0)}`} className="mx-auto max-h-[28rem] w-full" role="group" aria-label={label} style={{ direction: 'ltr' }}>
                {areas.map((a) => {
                    const [cx, cy] = middle(a.shape);
                    return (
                        <g key={a.key} {...(a.tip ? mark(a.tip) : {})}>
                            <path d={path(a.shape)} fill={a.fill} fillRule="evenodd" stroke="#78716c" strokeWidth="1.5" />
                            {a.text && fits(a.shape, a.name, 13) && (
                                <text x={cx} y={cy - 9 * grow} textAnchor="middle" fontSize={13 * grow} fill="#44403c" style={{ unicodeBidi: 'plaintext' }}>
                                    {a.name}
                                </text>
                            )}
                            {a.text && (
                                <text x={cx} y={cy + (fits(a.shape, a.name, 13) ? 13 : 5) * grow} textAnchor="middle" fontSize={15 * grow} fontWeight="600" fill="#1c1917" stroke="#fff" strokeWidth="3" paintOrder="stroke">
                                    {a.text}
                                </text>
                            )}
                        </g>
                    );
                })}
                {dots.map((d) => {
                    const [cx, cy] = xy(d.at);
                    return d.shape === 'diamond' ? (
                        <rect key={d.key} {...mark(d.tip)} x={cx - d.size} y={cy - d.size} width={d.size * 2} height={d.size * 2} transform={`rotate(45 ${cx} ${cy})`} fill={d.color} stroke="#fff" strokeWidth="1" />
                    ) : (
                        <circle key={d.key} {...mark(d.tip)} cx={cx} cy={cy} r={d.size} fill={d.color} stroke="#fff" strokeWidth="1" />
                    );
                })}
            </svg>
            {node}
        </div>
    );
}

/** Parts of one whole in a single bar, each named with its number so colour is never the only sign. */
export function SplitBar({ parts, number }: { parts: { key: string; label: string; value: number; color: string }[]; number: (value: number) => string }) {
    const { box, mark, node } = useTip();
    const total = parts.reduce((sum, p) => sum + p.value, 0);
    return (
        <div ref={box} className="relative">
            <div className="flex h-3 gap-0.5">
                {parts
                    .filter((p) => p.value > 0)
                    .map((p) => (
                        <div key={p.key} {...mark(`${p.label}: ${number(p.value)}`)} className="min-w-1 rounded-sm outline-offset-2" style={{ flexGrow: p.value / total, flexBasis: 0, background: p.color }} />
                    ))}
            </div>
            <ul className="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-sm">
                {parts.map((p) => (
                    <li key={p.key} className="flex items-center gap-1.5">
                        <span aria-hidden="true" className="size-2.5 rounded-sm" style={{ background: p.color }} />
                        {p.label}
                        <span className="font-medium tabular-nums">{number(p.value)}</span>
                    </li>
                ))}
            </ul>
            {node}
        </div>
    );
}

/** The same amount now and before, for each name: two thin bars on one scale. */
export function PairBars({ rows, names, colors = [INK.main, INK.other] }: { rows: { key: string; label: string; now: number; before: number; display: [string, string] }[]; names: [string, string]; colors?: [string, string] }) {
    const { box, mark, node } = useTip();
    const max = Math.max(...rows.flatMap((r) => [r.now, r.before]), 0);
    return (
        <div ref={box} className="relative">
            <ul className="mb-3 flex flex-wrap gap-4 text-sm">
                {names.map((name, i) => (
                    <li key={name} className="flex items-center gap-1.5">
                        <span aria-hidden="true" className="size-2.5 rounded-sm" style={{ background: colors[i] }} /> {name}
                    </li>
                ))}
            </ul>
            <div className="space-y-4">
                {rows.map((r) => (
                    <div key={r.key}>
                        <p className="text-sm">
                            <bdi>{r.label}</bdi>
                        </p>
                        {[r.now, r.before].map((value, i) => (
                            <div key={names[i]} {...mark(`${r.label} · ${names[i]}: ${r.display[i]}`)} className="mt-0.5 flex items-center gap-2 rounded outline-offset-2">
                                <div className="h-2.5 flex-1">
                                    <div className="h-full rounded-e" style={{ width: `${max > 0 && value > 0 ? Math.max(0.5, (value / max) * 100) : 0}%`, background: colors[i] }} />
                                </div>
                                <span className={`w-24 shrink-0 text-end text-sm tabular-nums ${i === 0 ? 'font-medium' : 'text-stone-600'}`}>{r.display[i]}</span>
                            </div>
                        ))}
                    </div>
                ))}
            </div>
            {node}
        </div>
    );
}

/** A small line of values over time, oldest at the left. The scale fits the values, so only their movement is to be read. */
export function Spark({ points, label, color = INK.main }: { points: { key: string; value: number; tip: ReactNode; at: number }[]; label: string; color?: string }) {
    const { box, mark, node } = useTip();
    const values = points.map((p) => p.value);
    const low = Math.min(...values);
    // A change of a few hundredths should not look like a steep fall.
    const room = Math.max(Math.max(...values) - low, 0.1);
    const middle = (Math.max(...values) + low) / 2;
    const first = points[0]?.at ?? 0;
    const time = (points[points.length - 1]?.at ?? 0) - first || 1;
    const x = (at: number) => 4 + ((at - first) / time) * 92;
    const y = (value: number) => 50 - ((value - middle) / room) * 80;
    return (
        <div ref={box} className="relative h-14" dir="ltr" role="group" aria-label={label}>
            <svg viewBox="0 0 100 100" preserveAspectRatio="none" className="h-full w-full" aria-hidden="true">
                <polyline points={points.map((p) => `${x(p.at)},${y(p.value)}`).join(' ')} fill="none" stroke={color} strokeWidth="2" vectorEffect="non-scaling-stroke" strokeLinejoin="round" />
            </svg>
            {points.map((p, i) => (
                <span key={p.key} {...mark(p.tip)} className="absolute flex size-6 -translate-x-1/2 -translate-y-1/2 items-center justify-center rounded-full" style={{ left: `${x(p.at)}%`, top: `${y(p.value)}%` }}>
                    <span className={`rounded-full ring-2 ring-white ${i === points.length - 1 ? 'size-2.5' : 'size-1.5'}`} style={{ background: color }} />
                </span>
            ))}
            {node}
        </div>
    );
}

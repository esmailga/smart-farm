import { formatDate, formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';

export interface IndexPoint {
    date: string;
    mean: number;
    p10: number | null;
    p90: number | null;
}

const W = 320;
const H = 110;
const PAD = { top: 8, right: 8, bottom: 18, left: 30 };

/** An area's index over time: the mean as a line, and the band where most of its pixels fall (10th–90th percentile). */
export default function IndexChart({ points, label }: { points: IndexPoint[]; label: string }) {
    const { t, locale, dir } = useTranslation();
    const date = (value: string) => (dir === 'rtl' ? `\u2067${formatDate(value, locale)}\u2069` : formatDate(value, locale));
    if (points.length === 0) return <p className="text-xs text-stone-500">{t('imagery.no_values')}</p>;

    const times = points.map((p) => new Date(`${p.date}T12:00:00`).getTime());
    const t0 = Math.min(...times);
    const t1 = Math.max(...times);
    const values = points.flatMap((p) => [p.mean, p.p10 ?? p.mean, p.p90 ?? p.mean]);
    const lo = Math.floor((Math.min(...values) - 0.05) * 10) / 10;
    const hi = Math.ceil((Math.max(...values) + 0.05) * 10) / 10;
    const x = (time: number) => PAD.left + (t1 === t0 ? 0.5 : (time - t0) / (t1 - t0)) * (W - PAD.left - PAD.right);
    const y = (v: number) => PAD.top + (1 - (v - lo) / (hi - lo || 1)) * (H - PAD.top - PAD.bottom);
    const line = points.map((p, i) => `${i ? 'L' : 'M'}${x(times[i]!).toFixed(1)},${y(p.mean).toFixed(1)}`).join(' ');
    const band = [
        ...points.map((p, i) => `${i ? 'L' : 'M'}${x(times[i]!).toFixed(1)},${y(p.p90 ?? p.mean).toFixed(1)}`),
        ...[...points].reverse().map((p, i) => `L${x(times[points.length - 1 - i]!).toFixed(1)},${y(p.p10 ?? p.mean).toFixed(1)}`),
        'Z',
    ].join(' ');
    const ticks = [lo, (lo + hi) / 2, hi];

    return (
        <svg viewBox={`0 0 ${W} ${H}`} className="w-full" role="img" aria-label={label} style={{ direction: 'ltr' }}>
            {ticks.map((v) => (
                <g key={v}>
                    <line x1={PAD.left} x2={W - PAD.right} y1={y(v)} y2={y(v)} stroke="#e7e5e4" />
                    <text x={PAD.left - 4} y={y(v) + 3} textAnchor="end" fontSize="9" fill="#78716c">
                        {formatNumber(v, locale, 2)}
                    </text>
                </g>
            ))}
            <path d={band} fill="#16a34a" fillOpacity="0.15" />
            <path d={line} fill="none" stroke="#15803d" strokeWidth="2" strokeLinejoin="round" />
            {points.map((p, i) => (
                <circle key={p.date} cx={x(times[i]!)} cy={y(p.mean)} r="2.5" fill="#15803d">
                    <title>{`${formatDate(p.date, locale)}: ${formatNumber(p.mean, locale, 2)}`}</title>
                </circle>
            ))}
            <text x={PAD.left} y={H - 4} fontSize="9" fill="#78716c">
                {date(points[0]!.date)}
            </text>
            <text x={W - PAD.right} y={H - 4} fontSize="9" fill="#78716c" textAnchor="end">
                {date(points[points.length - 1]!.date)}
            </text>
        </svg>
    );
}

import { formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';
import { Card } from './parts';

export interface BenchmarkMetric {
    key: string;
    label: string;
    unit: string | null;
    type: 'number' | 'money' | 'percent';
    yours: number | null;
    peer_avg: number | null;
    peer_median: number | null;
    diff_pct: number | null;
    higher_is_better: boolean;
    peer_count: number;
}

export interface PeerBenchmark {
    status: 'ready' | 'insufficient';
    peer_farms: number;
    min_farms: number;
    criteria: string[];
    metrics: BenchmarkMetric[];
}

/** Shows how the farm compares to anonymous farms in similar conditions across the platform. */
export default function BenchmarkCard({ benchmark }: { benchmark?: PeerBenchmark | null }) {
    const { t, locale } = useTranslation();
    if (!benchmark) return null;

    const fmt = (value: number | null, m: BenchmarkMetric) => {
        if (value === null) return '—';
        const digits = m.type === 'money' ? (Math.abs(value) >= 1000 ? 0 : 2) : Math.abs(value) < 10 ? 2 : Math.abs(value) < 1000 ? 1 : 0;
        const formatted = `\u2066${formatNumber(value, locale, digits)}\u2069`;
        return m.unit ? `${formatted} ${m.unit}` : formatted;
    };

    const note =
        benchmark.status === 'ready'
            ? t('analytics.benchmarks.based_on', { count: formatNumber(benchmark.peer_farms, locale) })
            : t('analytics.benchmarks.not_enough', {
                  count: formatNumber(benchmark.peer_farms, locale),
                  min: formatNumber(benchmark.min_farms, locale),
              });

    return (
        <Card title={t('analytics.benchmarks.title')} note={note}>
            {benchmark.criteria.length > 0 && (
                <ul className="mb-3 flex flex-wrap gap-1.5 text-xs text-stone-600">
                    {benchmark.criteria.map((criterion) => (
                        <li key={criterion} className="rounded-full border border-stone-200 bg-stone-50 px-2.5 py-0.5">
                            {criterion}
                        </li>
                    ))}
                </ul>
            )}
            {benchmark.status === 'ready' && benchmark.metrics.length > 0 && (
                <ul className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    {benchmark.metrics.map((m) => {
                        const good = m.diff_pct !== null && (m.higher_is_better ? m.diff_pct > 2 : m.diff_pct < -2);
                        const bad = m.diff_pct !== null && (m.higher_is_better ? m.diff_pct < -2 : m.diff_pct > 2);
                        const badgeClass = good
                            ? 'bg-green-50 text-green-800 border-green-200'
                            : bad
                              ? 'bg-amber-50 text-amber-900 border-amber-200'
                              : 'bg-stone-50 text-stone-700 border-stone-200';
                        return (
                            <li key={m.key} className="rounded-lg border border-stone-200 bg-stone-50/50 p-3.5">
                                <div className="flex items-start justify-between gap-2">
                                    <p className="text-sm font-medium text-stone-700">{m.label}</p>
                                    {m.diff_pct !== null && (
                                        <span className={`shrink-0 rounded-full border px-2 py-0.5 text-xs font-medium tabular-nums ${badgeClass}`} dir="ltr">
                                            {`${m.diff_pct > 0 ? '+' : ''}${formatNumber(m.diff_pct, locale, 1)}%`}
                                        </span>
                                    )}
                                </div>
                                <dl className="mt-2 grid grid-cols-2 gap-2 text-sm">
                                    <div>
                                        <dt className="text-xs text-stone-500">{t('analytics.benchmarks.your_farm')}</dt>
                                        <dd className="font-semibold tabular-nums">{fmt(m.yours, m)}</dd>
                                    </div>
                                    <div>
                                        <dt className="text-xs text-stone-500">{t('analytics.benchmarks.similar_avg')}</dt>
                                        <dd className="font-semibold tabular-nums text-stone-700">{fmt(m.peer_avg, m)}</dd>
                                    </div>
                                </dl>
                                {m.peer_median !== null && (
                                    <p className="mt-1.5 text-xs text-stone-500">
                                        {t('analytics.benchmarks.median', {
                                            value: fmt(m.peer_median, m),
                                            count: formatNumber(m.peer_count, locale),
                                        })}
                                    </p>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
        </Card>
    );
}

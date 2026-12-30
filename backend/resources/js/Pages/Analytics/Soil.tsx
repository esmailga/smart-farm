import { router } from '@inertiajs/react';
import { useState } from 'react';
import AnalyticsPage, { Card, DataTable, Empty, type AnalyticsProps } from '../../Components/analytics/AnalyticsPage';
import BenchmarkCard, { type PeerBenchmark } from '../../Components/analytics/BenchmarkCard';
import { Scatter } from '../../Components/analytics/charts';
import { SelectField } from '../../Components/ui';
import { formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';

type Level = 'low' | 'suitable' | 'high';

interface Measurement {
    key: string;
    name: string;
    method: string | null;
    points: { name: string; period: string; x: number; y: number; level: Level | null }[];
    link: { r: number; p: number } | null;
    levels: Record<Level, { label: string; n: number; y: number | null }> | null;
    sentence: string;
}

interface Data {
    crop_id: string | null;
    crops: { id: string; name: string }[];
    measurements: Measurement[];
    benchmark?: PeerBenchmark | null;
}

export default function SoilPage(props: AnalyticsProps<Data>) {
    const { t, locale } = useTranslation();
    const { data } = props;
    const [chosen, setChosen] = useState<string | null>(null);
    const number = (value: number, digits = 0) => formatNumber(value, locale, digits);

    if (!data || data.crops.length === 0) {
        return (
            <AnalyticsPage page={props} intro={t('analytics.soil.intro')} exportQuery={null}>
                <Empty>{t('analytics.no_harvests')}</Empty>
            </AnalyticsPage>
        );
    }

    // First the number that follows the yield most closely.
    const drawn = data.measurements.filter((m) => m.points.length >= 3);
    const ranged = data.measurements.some((m) => m.levels !== null);
    const shown = drawn.find((m) => m.key === chosen) ?? [...drawn].sort((a, b) => (a.link?.p ?? 2) - (b.link?.p ?? 2))[0];

    return (
        <AnalyticsPage page={props} intro={t('analytics.soil.intro')} exportQuery={data.measurements.length === 0 ? null : undefined}>
            <div className="sm:max-w-xs">
                <SelectField label={t('analytics.crop')} value={data.crop_id ?? ''} onChange={(e) => router.get(window.location.pathname, { crop: e.target.value }, { preserveScroll: true })}>
                    {data.crops.map((c) => (
                        <option key={c.id} value={c.id}>
                            {c.name}
                        </option>
                    ))}
                </SelectField>
            </div>

            {data.measurements.length === 0 ? (
                <Empty>{t('analytics.soil.none')}</Empty>
            ) : (
                <>
                    {shown && (
                        <Card title={shown.name} note={t('analytics.soil.dot_note')}>
                            <div className="grid items-start gap-6 md:grid-cols-2">
                                <Scatter
                                    xLabel={shown.name}
                                    yLabel={t('analytics.conditions.yield_share')}
                                    number={(v) => number(v, Math.abs(v) < 10 ? 2 : 0)}
                                    points={shown.points.map((p, i) => ({ key: `${p.name}${p.period}${i}`, x: p.x, y: p.y, tip: <bdi>{`${p.name}, ${p.period}: ${number(p.x, 2)} / ${number(p.y)}%`}</bdi> }))}
                                />
                                <div className="space-y-4">
                                    <SelectField label={t('analytics.soil.choose')} value={shown.key} onChange={(e) => setChosen(e.target.value)}>
                                        {drawn.map((m) => (
                                            <option key={m.key} value={m.key}>
                                                {m.name}
                                            </option>
                                        ))}
                                    </SelectField>
                                    <p className="text-sm text-stone-700">{shown.sentence}</p>
                                </div>
                            </div>
                        </Card>
                    )}
                    <Card title={t('analytics.soil.overview')} note={t('analytics.soil.yield_note')}>
                        <DataTable
                            rows={data.measurements}
                            rowKey={(m) => m.key}
                            columns={[
                                {
                                    label: t('analytics.soil.number'),
                                    cell: (m) => (
                                        <div>
                                            <bdi>{m.name}</bdi>
                                            {m.method && <p className="text-xs text-stone-500">{m.method}</p>}
                                        </div>
                                    ),
                                },
                                ...(ranged
                                    ? [
                                          {
                                              label: t('analytics.soil.by_level'),
                                              cell: (m: Measurement) => {
                                                  const found = Object.values(m.levels ?? {}).filter((l) => l.y !== null);
                                                  return found.length === 0 ? (
                                                      '—'
                                                  ) : (
                                                      <ul>
                                                          {found.map((l) => (
                                                              <li key={l.label}>{`${l.label}: \u2066${number(l.y!)}%\u2069 (${number(l.n)})`}</li>
                                                          ))}
                                                      </ul>
                                                  );
                                              },
                                          },
                                      ]
                                    : []),
                                { label: t('analytics.soil.link'), cell: (m) => <div>{m.sentence}</div> },
                            ]}
                        />
                        {ranged && <p className="mt-3 text-sm text-stone-600">{`${t('analytics.soil.levels_note')} ${t('analytics.soil.brackets')}`}</p>}
                    </Card>
                </>
            )}
            <BenchmarkCard benchmark={data.benchmark} />
            <p className="text-sm text-stone-600">{t('analytics.soil.how')}</p>
        </AnalyticsPage>
    );
}

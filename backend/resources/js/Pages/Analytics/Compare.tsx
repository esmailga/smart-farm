import { router } from '@inertiajs/react';
import AnalyticsPage, { Card, DataTable, Empty, type AnalyticsProps } from '../../Components/analytics/AnalyticsPage';
import { HBars } from '../../Components/analytics/charts';
import { SelectField } from '../../Components/ui';
import { formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';

type Measure = 'kg_ha' | 'kg_tree' | 'cost_kg' | 'profit' | 'kg_m3' | 'cases_100' | 'ndvi';

interface Data {
    crop_id: string | null;
    year: string | null;
    years: string[];
    crops: { id: string; name: string }[];
    farms: ({ id: string; name: string; kg: number } & Record<Measure, number | null>)[];
    measures: Measure[];
    without_addon: string[];
    currency: string;
}

export default function ComparePage(props: AnalyticsProps<Data>) {
    const { t, locale } = useTranslation();
    const { data } = props;
    const digits: Record<Measure, number> = { kg_ha: 0, kg_tree: 1, cost_kg: 2, profit: 0, kg_m3: 2, cases_100: 1, ndvi: 2 };
    const show = (measure: Measure, value: number | null) =>
        value === null ? '—' : `\u2066${formatNumber(value, locale, digits[measure])}\u2069${measure === 'cost_kg' || measure === 'profit' ? ` ${data?.currency ?? ''}` : ''}`;

    if (!data || data.crops.length === 0) {
        return (
            <AnalyticsPage page={props} intro={t('analytics.compare.intro')} exportQuery={null}>
                <Empty>{t('analytics.no_harvests')}</Empty>
            </AnalyticsPage>
        );
    }

    return (
        <AnalyticsPage page={props} intro={t('analytics.compare.intro')}>
            <div className="grid gap-4 sm:max-w-lg sm:grid-cols-2">
                <SelectField label={t('analytics.crop')} value={data.crop_id ?? ''} onChange={(e) => router.get(window.location.pathname, { crop: e.target.value }, { preserveScroll: true })}>
                    {data.crops.map((c) => (
                        <option key={c.id} value={c.id}>
                            {c.name}
                        </option>
                    ))}
                </SelectField>
                <SelectField label={t('analytics.compare.year')} value={data.year ?? ''} onChange={(e) => router.get(window.location.pathname, { crop: data.crop_id ?? '', year: e.target.value }, { preserveScroll: true })}>
                    {data.years.map((y) => (
                        <option key={y} value={y}>
                            {y}
                        </option>
                    ))}
                </SelectField>
            </div>
            {data.farms.length < 2 && <Empty>{t('analytics.compare.one_farm')}</Empty>}
            {data.without_addon.length > 0 && <p className="text-sm text-stone-600">{t('analytics.compare.without_addon', { farms: data.without_addon.join(t('analytics.list_separator')) })}</p>}
            {data.farms.length > 1 && (
                <div className="grid gap-6 md:grid-cols-2">
                    {/* Profit can be a loss, which a bar can't show from zero; it stays in the table. */}
                    {data.measures
                        .filter((m) => m !== 'profit')
                        .map((m) => (
                            <Card key={m} title={t(`analytics.measures.${m}`)}>
                                <HBars rows={data.farms.filter((f) => f[m] !== null).map((f) => ({ key: f.id, label: f.name, value: f[m] ?? 0, display: show(m, f[m]) }))} />
                            </Card>
                        ))}
                </div>
            )}
            <Card title={t('analytics.table')}>
                <DataTable
                    rows={data.farms}
                    rowKey={(f) => f.id}
                    columns={[
                        { label: t('analytics.farm'), cell: (f) => <bdi>{f.name}</bdi> },
                        { label: t('analytics.harvested_kg'), cell: (f) => formatNumber(f.kg, locale) },
                        ...data.measures.map((m) => ({ label: t(`analytics.measures.${m}`), cell: (f: Data['farms'][number]) => show(m, f[m]) })),
                    ]}
                />
            </Card>
        </AnalyticsPage>
    );
}

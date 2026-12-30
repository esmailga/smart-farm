import { Link, router } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { CropIcon } from '../../Components/CropIcon';
import { Button, SelectField, TextField, DataTable } from '../../Components/ui';
import AppLayout from '../../Layouts/AppLayout';
import { formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';

interface CropRef {
    code: string | null;
    name: string;
    image_url: string | null;
    leaf?: boolean;
}

interface Row {
    land_unit_id: string | null;
    land_unit: string | null;
    crop: CropRef | null;
    variety: string | null;
    season: string | null;
    kg: number;
    harvests: number;
    cuts: number | null;
    expected_kg: number | null;
    difference_pct: number | null;
    kg_per_plant: number | null;
    kg_per_ha: number | null;
}

interface Props {
    farm: { id: string; name: string; map_url: string; harvests_url: string };
    filters: { from: string | null; to: string | null; season_id: string | null };
    seasons: { value: string; label: string }[];
    report: {
        per_area: boolean;
        rows: Row[];
        crops: {
            crop_id: string;
            crop: CropRef | null;
            kg: number;
            harvests: number;
            expected_kg: number | null;
            similar_farms?: { peer_farms: number; kg_per_ha: number | null; kg_per_plant: number | null } | null;
        }[];
    };
}

/** Yield by area, crop, variety and season, with what the harvest plans expected. */
export default function YieldPage({ farm, filters, seasons, report }: Props) {
    const { t, locale } = useTranslation();
    const [from, setFrom] = useState(filters.from ?? '');
    const [to, setTo] = useState(filters.to ?? '');
    const [season, setSeason] = useState(filters.season_id ?? '');
    const kg = (value: number) => t('harvest.kg', { value: formatNumber(value, locale, 1) });

    const filter = (event: FormEvent) => {
        event.preventDefault();
        router.get(`/farms/${farm.id}/harvests/yield`, season ? { season_id: season } : { from, to }, { preserveScroll: true });
    };

    return (
        <AppLayout title={t('yield.title', { farm: farm.name })}>
            <nav className="sf-crumbs text-sm text-stone-500">
                <Link href={farm.map_url} className="hover:underline">
                    <bdi>{farm.name}</bdi>
                </Link>
                <span className="mx-1">›</span>
                <Link href={farm.harvests_url} className="hover:underline">
                    {t('harvest.list_heading')}
                </Link>
            </nav>
            <h1 className="mt-2 text-2xl font-semibold">{t('yield.heading')}</h1>

            <form onSubmit={filter} className="mt-4 flex flex-wrap items-end gap-3">
                <SelectField label={t('yield.season')} value={season} onChange={(e) => setSeason(e.target.value)}>
                    <option value="">{t('yield.by_dates')}</option>
                    {seasons.map((s) => (
                        <option key={s.value} value={s.value}>
                            {s.label}
                        </option>
                    ))}
                </SelectField>
                {!season && (
                    <>
                        <TextField label={t('harvest.from')} type="date" value={from} onChange={(e) => setFrom(e.target.value)} />
                        <TextField label={t('harvest.to')} type="date" value={to} onChange={(e) => setTo(e.target.value)} />
                    </>
                )}
                <Button type="submit" variant="primary">
                    {t('harvest.show')}
                </Button>
            </form>

            {report.rows.length === 0 ? (
                <p className="mt-6 rounded-lg border border-dashed border-stone-300 p-6 text-center text-stone-600">{t('yield.empty')}</p>
            ) : (
                <>
                    <ul className="mt-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        {report.crops.map((c) => (
                            <li key={c.crop_id} className="rounded-lg border border-stone-200 bg-white p-4">
                                <div className="flex items-center gap-2">
                                    <CropIcon code={c.crop?.code} src={c.crop?.image_url ?? null} label={c.crop?.name ?? ''} size={32} decorative />
                                    <bdi className="font-medium">{c.crop?.name}</bdi>
                                </div>
                                <p className="mt-2 text-xl font-semibold">{kg(c.kg)}</p>
                                {c.expected_kg !== null && <p className="text-sm text-stone-600">{t('plan.expected', { kg: kg(c.expected_kg) })}</p>}
                                {c.similar_farms && (c.similar_farms.kg_per_ha !== null || c.similar_farms.kg_per_plant !== null) && (
                                    <p className="mt-1 text-xs text-stone-600">
                                        {t('analytics.benchmarks.yield_peer_line', {
                                            value:
                                                c.similar_farms.kg_per_ha !== null
                                                    ? `${formatNumber(c.similar_farms.kg_per_ha, locale, 1)} ${t('analytics.units.kg_ha')}`
                                                    : `${formatNumber(c.similar_farms.kg_per_plant ?? 0, locale, 2)} ${t('analytics.units.kg_tree')}`,
                                            count: formatNumber(c.similar_farms.peer_farms, locale),
                                        })}
                                    </p>
                                )}
                            </li>
                        ))}
                    </ul>
                    <DataTable className="mt-6">
                            <thead className="bg-stone-50 text-stone-500">
                                <tr>
                                    <th className="px-3 py-2 text-start font-medium">{t('plant.land_unit')}</th>
                                    <th className="px-3 py-2 text-start font-medium">{t('crop.crop')}</th>
                                    <th className="px-3 py-2 text-start font-medium">{t('yield.season')}</th>
                                    <th className="px-3 py-2 text-start font-medium">{t('yield.actual')}</th>
                                    <th className="px-3 py-2 text-start font-medium">{t('yield.expected')}</th>
                                    <th className="px-3 py-2 text-start font-medium">{t('yield.difference')}</th>
                                    <th className="px-3 py-2 text-start font-medium">{t('yield.per_plant')}</th>
                                    <th className="px-3 py-2 text-start font-medium">{t('yield.per_ha')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-stone-100">
                                {report.rows.map((r, i) => (
                                    <tr key={i}>
                                        <td className="px-3 py-2">
                                            <bdi>{r.land_unit ?? t('common.none')}</bdi>
                                        </td>
                                        <td className="px-3 py-2">
                                            <bdi>{[r.crop?.name, r.variety].filter(Boolean).join(' · ')}</bdi>
                                        </td>
                                        <td className="px-3 py-2">{r.season ? <bdi>{r.season}</bdi> : t('common.none')}</td>
                                        <td className="px-3 py-2 font-medium">
                                            {kg(r.kg)}
                                            <p className="text-xs font-normal text-stone-500">
                                                {r.cuts !== null && r.crop?.leaf ? t('yield.cuts', { count: formatNumber(r.cuts, locale) }) : t('yield.harvests', { count: formatNumber(r.harvests, locale) })}
                                            </p>
                                        </td>
                                        <td className="px-3 py-2">{r.expected_kg !== null ? kg(r.expected_kg) : t('common.none')}</td>
                                        <td className={`px-3 py-2 ${r.difference_pct !== null && r.difference_pct < 0 ? 'text-red-700' : 'text-green-700'}`}>
                                            {r.difference_pct !== null ? `${r.difference_pct > 0 ? '+' : ''}${formatNumber(r.difference_pct, locale, 1)}%` : t('common.none')}
                                        </td>
                                        <td className="px-3 py-2">{r.kg_per_plant !== null ? kg(r.kg_per_plant) : report.per_area ? t('common.none') : '🔒'}</td>
                                        <td className="px-3 py-2">{r.kg_per_ha !== null ? kg(r.kg_per_ha) : report.per_area ? t('common.none') : '🔒'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </DataTable>
                    {!report.per_area && <p className="mt-2 text-xs text-stone-500">{t('yield.addon')}</p>}
                </>
            )}
        </AppLayout>
    );
}

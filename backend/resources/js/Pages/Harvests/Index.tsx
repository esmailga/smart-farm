import { Link, router } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { CropIcon } from '../../Components/CropIcon';
import { Button, TextField } from '../../Components/ui';
import AppLayout from '../../Layouts/AppLayout';
import { formatDate, formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';

interface CropRef {
    code: string | null;
    name: string;
    image_url: string | null;
}

interface SummaryCrop extends CropRef {
    crop_id: string;
    kg: number;
    grades: { grade: string | null; kg: number }[];
    varieties: { variety: string | null; kg: number }[];
}

interface HarvestRow {
    id: string;
    harvested_on: string;
    crop: CropRef | null;
    variety: string | null;
    land_unit: string | null;
    plant_count: number;
    notes: string | null;
    lots: { code: string; grade: string | null; quantity: number; unit: string; kg: number; warehouse: string }[];
}

interface Props {
    farm: { id: string; name: string; map_url: string };
    period: { from: string; to: string };
    summary: { by_variety: boolean; crops: SummaryCrop[] };
    harvests: HarvestRow[];
}

/** The farm's harvests for a period: totals per crop and grade, then each harvest and its lots. */
export default function HarvestsIndex({ farm, period, summary, harvests }: Props) {
    const { t, locale } = useTranslation();
    const [from, setFrom] = useState(period.from);
    const [to, setTo] = useState(period.to);
    const kg = (value: number) => t('harvest.kg', { value: formatNumber(value, locale, 1) });

    const filter = (event: FormEvent) => {
        event.preventDefault();
        router.get(`/farms/${farm.id}/harvests`, { from, to }, { preserveScroll: true });
    };

    return (
        <AppLayout title={t('harvest.list_title', { farm: farm.name })}>
            <nav className="text-sm text-stone-500">
                <Link href="/farms" className="hover:underline">
                    {t('nav.farms')}
                </Link>
                <span className="mx-1">›</span>
                <Link href={farm.map_url} className="hover:underline">
                    <bdi>{farm.name}</bdi>
                </Link>
            </nav>
            <h1 className="mt-2 text-2xl font-semibold">{t('harvest.list_heading')}</h1>

            <form onSubmit={filter} className="mt-4 flex flex-wrap items-end gap-3">
                <TextField label={t('harvest.from')} type="date" value={from} onChange={(e) => setFrom(e.target.value)} />
                <TextField label={t('harvest.to')} type="date" value={to} onChange={(e) => setTo(e.target.value)} />
                <Button type="submit" variant="primary">
                    {t('harvest.show')}
                </Button>
            </form>

            <section className="mt-6" aria-label={t('harvest.summary')}>
                <h2 className="text-lg font-medium">{t('harvest.summary')}</h2>
                {summary.crops.length === 0 ? (
                    <p className="mt-2 rounded-lg border border-dashed border-stone-300 p-6 text-center text-stone-600">{t('harvest.empty')}</p>
                ) : (
                    <ul className="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        {summary.crops.map((crop) => (
                            <li key={crop.crop_id} className="rounded-lg border border-stone-200 bg-white p-4">
                                <div className="flex items-center gap-3">
                                    <CropIcon code={crop.code} src={crop.image_url} label={crop.name} size={36} decorative />
                                    <div>
                                        <p className="font-medium">
                                            <bdi>{crop.name}</bdi>
                                        </p>
                                        <p className="text-xl font-semibold">{kg(crop.kg)}</p>
                                    </div>
                                </div>
                                <dl className="mt-3 divide-y divide-stone-100 text-sm">
                                    {crop.grades.map((g, i) => (
                                        <div key={i} className="flex justify-between py-1">
                                            <dt className="text-stone-500">{g.grade ?? t('harvest.no_grade')}</dt>
                                            <dd>{kg(g.kg)}</dd>
                                        </div>
                                    ))}
                                </dl>
                                {summary.by_variety && crop.varieties.length > 0 && (
                                    <dl className="mt-2 border-t border-stone-200 pt-2 text-sm">
                                        <p className="mb-1 text-xs font-medium text-stone-500">{t('harvest.by_variety')}</p>
                                        {crop.varieties.map((v, i) => (
                                            <div key={i} className="flex justify-between py-0.5">
                                                <dt className="text-stone-500">{v.variety ?? t('crop.any_variety')}</dt>
                                                <dd>{kg(v.kg)}</dd>
                                            </div>
                                        ))}
                                    </dl>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
                {!summary.by_variety && summary.crops.length > 0 && <p className="mt-2 text-xs text-stone-500">{t('harvest.variety_addon')}</p>}
            </section>

            {harvests.length > 0 && (
                <section className="mt-8">
                    <h2 className="text-lg font-medium">{t('harvest.records')}</h2>
                    <div className="mt-3 overflow-x-auto rounded-lg border border-stone-200 bg-white">
                        <table className="w-full text-sm">
                            <thead className="bg-stone-50 text-start text-stone-500">
                                <tr>
                                    <th className="px-3 py-2 text-start font-medium">{t('harvest.date')}</th>
                                    <th className="px-3 py-2 text-start font-medium">{t('crop.crop')}</th>
                                    <th className="px-3 py-2 text-start font-medium">{t('plant.land_unit')}</th>
                                    <th className="px-3 py-2 text-start font-medium">{t('harvest.plants')}</th>
                                    <th className="px-3 py-2 text-start font-medium">{t('harvest.lots')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-stone-100">
                                {harvests.map((h) => (
                                    <tr key={h.id} className="align-top">
                                        <td className="whitespace-nowrap px-3 py-2">{formatDate(h.harvested_on, locale)}</td>
                                        <td className="px-3 py-2">
                                            <span className="inline-flex items-center gap-2">
                                                <CropIcon code={h.crop?.code} src={h.crop?.image_url} label={h.crop?.name ?? ''} size={22} decorative />
                                                <bdi>{[h.crop?.name, h.variety].filter(Boolean).join(' · ')}</bdi>
                                            </span>
                                        </td>
                                        <td className="px-3 py-2">{h.land_unit ? <bdi>{h.land_unit}</bdi> : t('common.none')}</td>
                                        <td className="px-3 py-2">{formatNumber(h.plant_count, locale)}</td>
                                        <td className="px-3 py-2">
                                            <ul className="space-y-0.5">
                                                {h.lots.map((lot) => (
                                                    <li key={lot.code}>
                                                        <span className="font-mono text-xs" dir="ltr">
                                                            {lot.code}
                                                        </span>{' '}
                                                        · {lot.grade ?? t('harvest.no_grade')} · {formatNumber(lot.quantity, locale, 2)} {lot.unit} · <bdi>{lot.warehouse}</bdi>
                                                    </li>
                                                ))}
                                            </ul>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>
            )}
        </AppLayout>
    );
}

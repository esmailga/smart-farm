import { Link } from '@inertiajs/react';
import { CropIcon } from '../../Components/CropIcon';
import { lastReading, type FruitRow } from '../../Components/plant/PlantFruit';
import AppLayout from '../../Layouts/AppLayout';
import { formatDate, formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';

interface CropRef {
    code: string | null;
    name: string;
    image_url: string | null;
}

interface Props {
    farm: { id: string; name: string; map_url: string };
    estimates: { land_unit: string | null; crop: CropRef | null; stage: string; method: string; counted_on: string; estimated_total: number }[];
    counts: {
        id: string;
        counted_on: string;
        crop: CropRef | null;
        plant: { tag_code: string; url: string } | null;
        land_unit: string | null;
        stage: string;
        method: string;
        count: number;
        sample_size: number | null;
        plants_total: number | null;
        estimated_total: number;
        by: string | null;
    }[];
    fruits: FruitRow[];
    labels_url: string;
}

/** The farm's fruit: latest estimate per area, every count, and the tagged sample fruits. */
export default function FruitIndex({ farm, estimates, counts, fruits, labels_url }: Props) {
    const { t, locale } = useTranslation();
    const cropName = (crop: CropRef | null) => (
        <span className="inline-flex items-center gap-2">
            <CropIcon code={crop?.code} src={crop?.image_url ?? null} label={crop?.name ?? ''} size={22} decorative />
            <bdi>{crop?.name ?? t('crop.no_crop')}</bdi>
        </span>
    );

    return (
        <AppLayout title={t('fruit.page_title', { farm: farm.name })}>
            <nav className="text-sm text-stone-500">
                <Link href="/farms" className="hover:underline">
                    {t('nav.farms')}
                </Link>
                <span className="mx-1">›</span>
                <Link href={farm.map_url} className="hover:underline">
                    <bdi>{farm.name}</bdi>
                </Link>
            </nav>
            <h1 className="mt-2 text-2xl font-semibold">{t('fruit.page_heading')}</h1>
            <p className="mt-1 text-sm text-stone-600">{t('fruit.page_help')}</p>

            <section className="mt-6">
                <h2 className="text-lg font-medium">{t('fruit.estimates')}</h2>
                {estimates.length === 0 ? (
                    <p className="mt-2 rounded-lg border border-dashed border-stone-300 p-6 text-center text-stone-600">{t('fruit.no_estimates')}</p>
                ) : (
                    <ul className="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        {estimates.map((e, i) => (
                            <li key={i} className="rounded-lg border border-stone-200 bg-white p-4">
                                <p className="text-sm text-stone-500">
                                    <bdi>{e.land_unit ?? t('common.none')}</bdi>
                                </p>
                                <div className="mt-1">{cropName(e.crop)}</div>
                                <p className="mt-2 text-2xl font-semibold">{formatNumber(e.estimated_total, locale)}</p>
                                <p className="text-xs text-stone-500">
                                    {e.stage} · {e.method} · {formatDate(e.counted_on, locale)}
                                </p>
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            <section className="mt-8">
                <div className="flex items-center justify-between">
                    <h2 className="text-lg font-medium">{t('fruit.sample_fruits')}</h2>
                    {fruits.some((f) => f.status === 'growing') && (
                        <a href={labels_url} className="text-sm font-medium text-green-700 hover:underline">
                            {t('fruit.print_labels')}
                        </a>
                    )}
                </div>
                {fruits.length === 0 ? (
                    <p className="mt-2 text-sm text-stone-600">{t('fruit.no_samples_farm')}</p>
                ) : (
                    <div className="mt-3 overflow-x-auto rounded-lg border border-stone-200 bg-white">
                        <table className="w-full text-sm">
                            <thead className="bg-stone-50 text-stone-500">
                                <tr>
                                    <th className="px-3 py-2 text-start font-medium">{t('fruit.tag')}</th>
                                    <th className="px-3 py-2 text-start font-medium">{t('fruit.plant')}</th>
                                    <th className="px-3 py-2 text-start font-medium">{t('fruit.status')}</th>
                                    <th className="px-3 py-2 text-start font-medium">{t('fruit.last_reading')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-stone-100">
                                {fruits.map((f) => (
                                    <tr key={f.id}>
                                        <td className="px-3 py-2">
                                            <Link href={f.url} className="font-mono text-green-800 hover:underline" dir="ltr">
                                                {f.tag_code}
                                            </Link>
                                        </td>
                                        <td className="px-3 py-2">
                                            {f.plant ? (
                                                <Link href={f.plant.url} className="font-mono hover:underline" dir="ltr">
                                                    {f.plant.tag_code}
                                                </Link>
                                            ) : (
                                                t('common.none')
                                            )}
                                        </td>
                                        <td className="px-3 py-2">{f.status_label}</td>
                                        <td className="px-3 py-2 text-stone-600">{lastReading(f, t, locale)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </section>

            <section className="mt-8">
                <h2 className="text-lg font-medium">{t('fruit.all_counts')}</h2>
                {counts.length === 0 ? (
                    <p className="mt-2 text-sm text-stone-600">{t('fruit.no_counts')}</p>
                ) : (
                    <div className="mt-3 overflow-x-auto rounded-lg border border-stone-200 bg-white">
                        <table className="w-full text-sm">
                            <thead className="bg-stone-50 text-stone-500">
                                <tr>
                                    <th className="px-3 py-2 text-start font-medium">{t('fruit.counted_on')}</th>
                                    <th className="px-3 py-2 text-start font-medium">{t('crop.crop')}</th>
                                    <th className="px-3 py-2 text-start font-medium">{t('fruit.where')}</th>
                                    <th className="px-3 py-2 text-start font-medium">{t('fruit.stage')}</th>
                                    <th className="px-3 py-2 text-start font-medium">{t('fruit.count')}</th>
                                    <th className="px-3 py-2 text-start font-medium">{t('fruit.estimated_total')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-stone-100">
                                {counts.map((c) => (
                                    <tr key={c.id}>
                                        <td className="whitespace-nowrap px-3 py-2">{formatDate(c.counted_on, locale)}</td>
                                        <td className="px-3 py-2">{cropName(c.crop)}</td>
                                        <td className="px-3 py-2">
                                            {c.plant ? (
                                                <Link href={c.plant.url} className="font-mono hover:underline" dir="ltr">
                                                    {c.plant.tag_code}
                                                </Link>
                                            ) : (
                                                <bdi>{c.land_unit ?? t('common.none')}</bdi>
                                            )}
                                        </td>
                                        <td className="px-3 py-2">
                                            {c.stage} <span className="text-stone-500">· {c.method}</span>
                                        </td>
                                        <td className="px-3 py-2">
                                            {formatNumber(c.count, locale)}
                                            {c.sample_size !== null && <span className="text-stone-500"> · {t('fruit.on_plants', { count: formatNumber(c.sample_size, locale) })}</span>}
                                        </td>
                                        <td className="px-3 py-2 font-medium">
                                            {formatNumber(c.estimated_total, locale)}
                                            {c.plants_total !== null && !c.plant && <span className="font-normal text-stone-500"> · {t('fruit.for_plants', { count: formatNumber(c.plants_total, locale) })}</span>}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </section>
        </AppLayout>
    );
}

import { Link } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import PlantDetails from '../../Components/map/PlantDetails';
import PlantFruit, { type PlantFruitData } from '../../Components/plant/PlantFruit';
import PlantTimeline from '../../Components/plant/PlantTimeline';
import AppLayout from '../../Layouts/AppLayout';
import { formatDateTime } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';
import type { Plant, TimelineEntry } from '../../types/farm';

interface Props {
    farm: { id: string; name: string; organization: string; map_url: string };
    plant: Plant;
    qrSvg: string;
    timeline: TimelineEntry[];
    fruit: PlantFruitData | null;
    can: { edit: boolean; note: boolean; report: boolean; fruit: boolean };
    urls: { notes: string; timeline: string; report: string };
    limits: { photos: number; photo_mb: number };
}

/** The plant card: what a scanned tag opens, with the plant's full history. */
export default function PlantShow({ farm, plant, qrSvg, timeline, fruit, can, urls, limits }: Props) {
    const { t, locale } = useTranslation();
    const [entries, setEntries] = useState(timeline);
    useEffect(() => setEntries(timeline), [timeline]);

    return (
        <AppLayout title={t('plant.card_title', { tag: plant.tag_code })}>
            <nav className="text-sm text-stone-500" aria-label={t('plant.breadcrumb')}>
                <Link href="/farms" className="hover:underline">
                    {t('nav.farms')}
                </Link>
                <span className="mx-1">›</span>
                <Link href={farm.map_url} className="hover:underline">
                    <bdi>{farm.name}</bdi>
                </Link>
                {plant.land_unit_path.map((unit) => (
                    <span key={unit.id}>
                        <span className="mx-1">›</span>
                        <bdi>{unit.name}</bdi>
                    </span>
                ))}
            </nav>

            <div className="mt-4 grid gap-6 md:grid-cols-[1fr_16rem]">
                <section className="rounded-xl border border-stone-200 bg-white p-5">
                    <p className="text-sm text-stone-500">{t('plant.panel_title')}</p>
                    <h1 className="text-2xl font-semibold" dir="ltr">
                        <span className="inline-block">{plant.tag_code}</span>
                    </h1>
                    <div className="mt-4">
                        <PlantDetails plant={plant} />
                    </div>
                    <p className="mt-4 text-xs text-stone-500">
                        {plant.updated_at && t('plant.updated_at', { date: formatDateTime(plant.updated_at, locale) })}
                    </p>
                    {fruit && <PlantFruit plantId={plant.id} tag={plant.tag_code} data={fruit} canRecord={can.fruit} />}
                    <PlantTimeline entries={entries} canNote={can.note} notesUrl={urls.notes} maxPhotos={limits.photos} maxPhotoMb={limits.photo_mb} onChange={setEntries} />
                </section>

                <aside className="space-y-3">
                    <div className="rounded-xl border border-stone-200 bg-white p-4 text-center">
                        <div className="mx-auto w-48 [&_svg]:h-auto [&_svg]:w-full" dangerouslySetInnerHTML={{ __html: qrSvg }} />
                        <p className="mt-2 font-mono text-sm font-semibold" dir="ltr">
                            {plant.tag_code}
                        </p>
                        <p className="text-xs text-stone-500">{t('plant.qr_hint')}</p>
                    </div>
                    <a href={`/farms/${farm.id}/labels?ids[]=${plant.id}`} className="block rounded-md border border-stone-300 bg-white px-3 py-2 text-center text-sm font-medium hover:bg-stone-50">
                        {t('plant.print_label')}
                    </a>
                    {can.report && (
                        <Link href={urls.report} className="block rounded-md border border-red-300 bg-white px-3 py-2 text-center text-sm font-medium text-red-700 hover:bg-red-50">
                            {t('cases.report_problem')}
                        </Link>
                    )}
                    <Link href={farm.map_url} className="block rounded-md bg-green-700 px-3 py-2 text-center text-sm font-medium text-white hover:bg-green-800">
                        {t('plant.show_on_map')}
                    </Link>
                </aside>
            </div>
        </AppLayout>
    );
}

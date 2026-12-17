import { Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import PlantDetails from '../../Components/map/PlantDetails';
import HarvestDialog from '../../Components/map/HarvestDialog';
import DesuckerDialog from '../../Components/plant/DesuckerDialog';
import PlantFruit, { type PlantFruitData } from '../../Components/plant/PlantFruit';
import PlantStems, { type PlantStemsData, type StemRow } from '../../Components/plant/PlantStems';
import { Alert } from '../../Components/ui';
import PlantTimeline from '../../Components/plant/PlantTimeline';
import AppLayout from '../../Layouts/AppLayout';
import { formatDate, formatDateTime } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';
import type { CropOption, HarvestOptions, Option, Plant, TimelineEntry } from '../../types/farm';

interface Props {
    farm: { id: string; name: string; organization: string; map_url: string };
    plant: Plant;
    qrSvg: string;
    timeline: TimelineEntry[];
    fruit: PlantFruitData | null;
    stems: PlantStemsData | null;
    harvest: { options: HarvestOptions; crops: CropOption[]; url: string; manage_url: string | null } | null;
    taskWorkers: Option[];
    can: { edit: boolean; note: boolean; report: boolean; fruit: boolean; stems: boolean; tasks_manage: boolean };
    urls: { notes: string; timeline: string; report: string };
    limits: { photos: number; photo_mb: number };
}

/** The plant card: what a scanned tag opens, with the plant's full history. */
export default function PlantShow({ farm, plant, qrSvg, timeline, fruit, stems, harvest, taskWorkers, can, urls, limits }: Props) {
    const { t, locale } = useTranslation();
    const [entries, setEntries] = useState(timeline);
    useEffect(() => setEntries(timeline), [timeline]);
    const [harvesting, setHarvesting] = useState<StemRow[] | null>(null);
    const [desuckering, setDesuckering] = useState(false);
    const [notice, setNotice] = useState<string | null>(null);
    const reload = () => router.reload({ only: ['stems', 'timeline', 'plant', 'fruit'] });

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
                    {notice && (
                        <div className="mt-4">
                            <Alert tone="success">{notice}</Alert>
                        </div>
                    )}
                    {stems && (
                        <PlantStems
                            data={stems}
                            canRecord={can.stems}
                            onHarvest={harvest ? (list) => setHarvesting(list) : null}
                            onDesucker={can.stems ? () => setDesuckering(true) : null}
                        />
                    )}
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
            {harvesting && harvest && (
                <HarvestDialog
                    source={{ plantIds: [plant.id] }}
                    crop={plant.crop_id ? { crop_id: plant.crop_id, crop_variety_id: plant.crop_variety_id, rootstock_id: null } : null}
                    crops={harvest.crops}
                    options={harvest.options}
                    url={harvest.url}
                    manageUrl={harvest.manage_url}
                    stems={harvesting.map((stem) => ({ id: stem.id, label: stem.label }))}
                    onClose={() => setHarvesting(null)}
                    onSaved={(lots) => {
                        setHarvesting(null);
                        setNotice(t('harvest.saved', { lots: lots.join(locale === 'ar' ? '، ' : ', ') }));
                        reload();
                    }}
                />
            )}
            {desuckering && stems && (
                <DesuckerDialog
                    url={stems.urls.desucker}
                    plantIds={[plant.id]}
                    mats={1}
                    canPlanNext={can.tasks_manage}
                    workers={taskWorkers}
                    units={plant.land_unit_path}
                    landUnitId={plant.land_unit_id}
                    onClose={() => setDesuckering(false)}
                    onSaved={(_, nextDue) => {
                        setDesuckering(false);
                        setNotice(nextDue ? t('stems.desucker_saved_next', { count: 1, date: formatDate(nextDue, locale) }) : t('stems.desucker_saved', { count: 1 }));
                        reload();
                    }}
                />
            )}
        </AppLayout>
    );
}

import { useMemo, useState } from 'react';
import { formatDate, formatNumber } from '../../lib/format';
import { http, HttpError } from '../../lib/http';
import { useTranslation } from '../../lib/i18n';
import type { TimelineEntry } from '../../types/farm';

interface Props {
    entries: TimelineEntry[];
    canNote: boolean;
    notesUrl: string;
    maxPhotos: number;
    maxPhotoMb: number;
    onChange: (entries: TimelineEntry[]) => void;
}

const FIELD_LABELS: Record<string, string> = {
    status: 'plant.status',
    health_score: 'plant.health_score',
    land_unit_id: 'plant.land_unit',
    crop_id: 'crop.crop',
    crop_variety_id: 'crop.variety',
    rootstock_id: 'crop.rootstock',
    location: 'plant.location',
    planted_at: 'plant.planted_at',
    height_cm: 'plant.height_cm',
    canopy_diameter_cm: 'plant.canopy_diameter_cm',
    trunk_circumference_cm: 'plant.trunk_circumference_cm',
    row_no: 'plant.row_no',
    position_no: 'plant.position_no',
    source: 'plant.source',
    notes: 'plant.notes',
};

const DOT: Record<TimelineEntry['type'], string> = {
    added: 'bg-green-700',
    changed: 'bg-stone-400',
    stage: 'bg-amber-500',
    harvest: 'bg-orange-600',
    fertilizer: 'bg-lime-600',
    fruit_count: 'bg-rose-500',
    note: 'bg-sky-600',
    treatment: 'bg-red-600',
    task: 'bg-violet-600',
    watering: 'bg-cyan-600',
    stem: 'bg-yellow-500',
};

/** Filter chips, in the order shown. "added" entries are listed with the changes. */
const FILTERS = ['fertilizer', 'irrigation', 'treatment', 'task', 'stage', 'stem', 'harvest', 'fruit_count', 'note', 'changed'] as const;
type Filter = (typeof FILTERS)[number];
const filterOf = (type: TimelineEntry['type']): Filter => (type === 'added' ? 'changed' : type === 'watering' ? 'irrigation' : type);

/** A plant's history, newest first, with a form to add a note and photos. */
export default function PlantTimeline({ entries, canNote, notesUrl, maxPhotos, maxPhotoMb, onChange }: Props) {
    const { t, locale } = useTranslation();
    const today = new Date().toISOString().slice(0, 10);
    const [open, setOpen] = useState(false);
    const [body, setBody] = useState('');
    const [date, setDate] = useState(today);
    const [photos, setPhotos] = useState<File[]>([]);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const [zoom, setZoom] = useState<string | null>(null);
    const [filter, setFilter] = useState<Filter | null>(null);
    const counts = useMemo(() => {
        const result: Partial<Record<Filter, number>> = {};
        entries.forEach((entry) => {
            const key = filterOf(entry.type);
            result[key] = (result[key] ?? 0) + 1;
        });
        return result;
    }, [entries]);
    const shown = filter ? entries.filter((entry) => filterOf(entry.type) === filter) : entries;
    const arrow = locale === 'ar' ? ' ← ' : ' → ';

    const pickPhotos = (files: FileList | null) => {
        const list = Array.from(files ?? []);
        const tooBig = list.find((file) => file.size > maxPhotoMb * 1024 * 1024);
        if (list.length > maxPhotos) {
            setErrors({ photos: t('history.too_many_photos', { count: maxPhotos }) });
        } else if (tooBig) {
            setErrors({ photos: t('history.photo_too_big', { mb: maxPhotoMb }) });
        } else {
            setErrors({});
        }
        setPhotos(list.slice(0, maxPhotos));
    };

    const save = async () => {
        setSaving(true);
        setErrors({});
        const form = new FormData();
        form.append('observed_on', date);
        form.append('body', body);
        photos.forEach((photo) => form.append('photos[]', photo));
        try {
            const result = await http.post<{ timeline: TimelineEntry[] }>(notesUrl, form);
            onChange(result.timeline);
            setBody('');
            setPhotos([]);
            setDate(today);
            setOpen(false);
        } catch (error) {
            if (error instanceof HttpError && error.status === 413) {
                setErrors({ photos: t('history.photo_too_big', { mb: maxPhotoMb }) });
            } else {
                setErrors(error instanceof HttpError && error.status === 422 ? error.fieldErrors() : { body: t('common.error') });
            }
        } finally {
            setSaving(false);
        }
    };

    const remove = async (entry: TimelineEntry) => {
        if (entry.type !== 'note' || !window.confirm(t('history.confirm_delete'))) return;
        const result = await http.delete<{ timeline: TimelineEntry[] }>(`${notesUrl}/${entry.note_id}`);
        onChange(result.timeline);
    };

    const photoError = Object.entries(errors).find(([key]) => key.startsWith('photos'))?.[1];

    const others = (entry: TimelineEntry) =>
        'with_others' in entry && entry.with_others ? <p className="text-xs text-stone-500">{t('history.with_others', { count: formatNumber(entry.with_others, locale) })}</p> : null;

    const content = (entry: TimelineEntry) => {
        switch (entry.type) {
            case 'added':
                return (
                    <p className="text-sm font-medium">
                        {t('history.added')}
                        {entry.planted_at && <span className="font-normal text-stone-600"> · {t('history.planted_on', { date: formatDate(entry.planted_at, locale) })}</span>}
                    </p>
                );
            case 'changed':
                return (
                    <div className="text-sm">
                        <ul className="space-y-0.5">
                            {entry.changes.map((change) => (
                                <li key={change.field}>
                                    <span className="font-medium">{t(FIELD_LABELS[change.field] ?? 'plant.notes')}</span>
                                    {': '}
                                    {change.field === 'location' ? (
                                        t('history.moved')
                                    ) : (
                                        <>
                                            {change.from !== null && (
                                                <>
                                                    <bdi className="text-stone-500 line-through">{change.from}</bdi>
                                                    {arrow}
                                                </>
                                            )}
                                            <bdi>{change.to ?? t('common.none')}</bdi>
                                        </>
                                    )}
                                </li>
                            ))}
                        </ul>
                        {others(entry)}
                    </div>
                );
            case 'stage':
                return (
                    <div className="text-sm">
                        <p>
                            <span className="font-medium">{t('history.stage', { stage: entry.stage })}</span>
                            {entry.deviation_days !== null && entry.deviation_days !== 0 && (
                                <span className="text-amber-700"> ({t(entry.deviation_days < 0 ? 'stage.ahead' : 'stage.behind', { days: formatNumber(Math.abs(entry.deviation_days), locale) })})</span>
                            )}
                            {entry.deviation_days === 0 && <span className="text-green-700"> ({t('history.on_time')})</span>}
                        </p>
                        {others(entry)}
                        {entry.body && <p className="mt-1 whitespace-pre-line text-stone-700">{entry.body}</p>}
                    </div>
                );
            case 'harvest':
                return (
                    <div className="text-sm">
                        <p className="font-medium">
                            {t('history.harvest', { crop: entry.crop ?? '' })}
                            {entry.area && <span className="font-normal text-stone-600"> · {t('history.whole_area', { area: entry.area })}</span>}
                        </p>
                        <ul className="text-stone-700">
                            {entry.lots.map((lot) => (
                                <li key={lot.code}>
                                    <bdi>{lot.grade ?? t('harvest.no_grade')}</bdi>: {formatNumber(lot.quantity, locale, 2)} {lot.unit} ·{' '}
                                    <span dir="ltr">{lot.code}</span>
                                </li>
                            ))}
                        </ul>
                        {others(entry)}
                        {entry.body && <p className="mt-1 whitespace-pre-line text-stone-700">{entry.body}</p>}
                    </div>
                );
            case 'fertilizer':
                return (
                    <div className="text-sm">
                        <p className="font-medium">{t('fertilizer.history', { item: entry.item ?? '' })}</p>
                        <p className="text-stone-700">
                            {t('fertilizer.history_area', { area: entry.area ?? t('fertilizer.whole_farm'), amount: `${formatNumber(entry.quantity, locale, 3)} ${entry.unit}` })} · {entry.method}
                            {entry.plan && <span className="text-stone-500"> · <bdi>{entry.plan}</bdi></span>}
                        </p>
                        {entry.body && <p className="mt-1 whitespace-pre-line text-stone-700">{entry.body}</p>}
                    </div>
                );
            case 'fruit_count':
                return (
                    <div className="text-sm">
                        <p className="font-medium">{t('fruit.history', { count: formatNumber(entry.count, locale), stage: entry.stage })}</p>
                        <p className="text-stone-600">{entry.sampled ? t('fruit.history_sampled') : entry.method}</p>
                        {entry.body && <p className="mt-1 whitespace-pre-line text-stone-700">{entry.body}</p>}
                    </div>
                );
            case 'treatment':
            case 'task':
            case 'watering':
                return (
                    <div className="text-sm">
                        <p className="font-medium">
                            <bdi>{entry.type === 'treatment' ? entry.title : t(entry.type === 'task' ? 'history.task' : 'watering.history', { title: entry.title, method: entry.title })}</bdi>
                            {entry.details.length > 0 && <span className="font-normal text-stone-600"> · {entry.details.join(' · ')}</span>}
                        </p>
                        {entry.area && <p className="text-stone-600">{entry.area}</p>}
                        {entry.applications.map((application, i) => (
                            <p key={i} className="text-stone-700">
                                {t('history.treated_on', { date: application.date ? formatDate(application.date, locale) : '—', products: application.products || '—' })}
                            </p>
                        ))}
                        {entry.body && <p className="mt-1 whitespace-pre-line text-stone-700">{entry.body}</p>}
                    </div>
                );
            case 'stem':
                return (
                    <div className="text-sm">
                        <p className="font-medium">{entry.text}</p>
                        {entry.body && <p className="mt-1 whitespace-pre-line text-stone-700">{entry.body}</p>}
                    </div>
                );
            case 'note':
                return entry.body ? <p className="mt-0.5 whitespace-pre-line text-sm text-stone-800">{entry.body}</p> : null;
        }
    };

    return (
        <section className="mt-6" aria-labelledby="plant-history">
            <div className="flex items-center justify-between gap-2">
                <h2 id="plant-history" className="text-lg font-semibold">
                    {t('history.title')}
                </h2>
                {canNote && !open && (
                    <button type="button" onClick={() => setOpen(true)} className="rounded-md bg-green-700 px-3 py-1.5 text-sm font-medium text-white hover:bg-green-800">
                        {t('history.add_note')}
                    </button>
                )}
            </div>

            {open && (
                <form
                    className="mt-3 space-y-3 rounded-lg border border-stone-200 bg-stone-50 p-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        void save();
                    }}
                >
                    <label className="block text-sm">
                        <span className="font-medium">{t('history.note')}</span>
                        <textarea value={body} onChange={(e) => setBody(e.target.value)} rows={3} maxLength={5000} className="mt-1 w-full rounded-md border border-stone-300 bg-white px-2 py-1.5" />
                        {errors.body && <span className="mt-1 block text-red-700">{errors.body}</span>}
                    </label>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <label className="block text-sm">
                            <span className="font-medium">{t('history.date')}</span>
                            <input type="date" value={date} max={today} onChange={(e) => setDate(e.target.value)} className="mt-1 w-full rounded-md border border-stone-300 bg-white px-2 py-1.5" />
                            {errors.observed_on && <span className="mt-1 block text-red-700">{errors.observed_on}</span>}
                        </label>
                        <label className="block text-sm">
                            <span className="font-medium">{t('history.photos')}</span>
                            <input type="file" accept="image/*" multiple onChange={(e) => pickPhotos(e.target.files)} className="mt-1 block w-full text-sm" />
                            <span className="mt-1 block text-xs text-stone-500">{t('history.photos_hint', { count: maxPhotos, mb: maxPhotoMb })}</span>
                            {photoError && <span className="mt-1 block text-red-700">{photoError}</span>}
                        </label>
                    </div>
                    {photos.length > 0 && (
                        <div className="flex flex-wrap gap-2">
                            {photos.map((photo) => (
                                <img key={photo.name + photo.size} src={URL.createObjectURL(photo)} alt="" className="h-16 w-16 rounded object-cover" />
                            ))}
                        </div>
                    )}
                    <div className="flex gap-2">
                        <button type="submit" disabled={saving} className="rounded-md bg-green-700 px-3 py-1.5 text-sm font-medium text-white hover:bg-green-800 disabled:opacity-60">
                            {saving ? t('common.saving') : t('common.save')}
                        </button>
                        <button type="button" onClick={() => setOpen(false)} className="rounded-md border border-stone-300 bg-white px-3 py-1.5 text-sm">
                            {t('common.cancel')}
                        </button>
                    </div>
                </form>
            )}

            {entries.length > 0 && (
                <div className="mt-3 flex flex-wrap gap-1.5" role="group" aria-label={t('history.title')}>
                    {[null, ...FILTERS.filter((key) => counts[key])].map((key) => (
                        <button
                            key={key ?? 'all'}
                            type="button"
                            aria-pressed={filter === key}
                            onClick={() => setFilter(key)}
                            className={`rounded-full border px-2.5 py-1 text-xs ${filter === key ? 'border-green-700 bg-green-700 text-white' : 'border-stone-300 bg-white text-stone-700 hover:bg-stone-50'}`}
                        >
                            {key ? t(`history.filters.${key}`) : t('history.filter_all')}
                            <span className="ms-1 opacity-75">{formatNumber(key ? (counts[key] ?? 0) : entries.length, locale)}</span>
                        </button>
                    ))}
                </div>
            )}

            {entries.length === 0 ? (
                <p className="mt-3 text-sm text-stone-500">{t('history.empty')}</p>
            ) : shown.length === 0 ? (
                <p className="mt-3 text-sm text-stone-500">{t('history.filter_empty')}</p>
            ) : (
                <ol className="mt-4 space-y-4 border-s border-stone-200 ps-4">
                    {shown.map((entry) => (
                        <li key={entry.id} className="relative">
                            <span className={`absolute -start-[1.3rem] top-1.5 h-2.5 w-2.5 rounded-full ${DOT[entry.type]}`} aria-hidden />
                            <p className="text-xs text-stone-500">
                                {formatDate(entry.date, locale)}
                                {entry.by && (
                                    <>
                                        {' · '}
                                        <bdi>{entry.by}</bdi>
                                    </>
                                )}
                            </p>
                            {content(entry)}
                            {entry.type === 'note' && entry.photos.length > 0 && (
                                <div className="mt-2 flex flex-wrap gap-2">
                                    {entry.photos.map((photo) => (
                                        <button key={photo.id} type="button" onClick={() => setZoom(photo.url)} aria-label={t('history.open_photo')}>
                                            <img src={photo.url} alt="" loading="lazy" className="h-20 w-20 rounded object-cover" />
                                        </button>
                                    ))}
                                </div>
                            )}
                            {entry.type === 'note' && entry.can_delete && (
                                <button type="button" onClick={() => void remove(entry)} className="mt-1 text-xs text-red-700 hover:underline">
                                    {t('common.delete')}
                                </button>
                            )}
                        </li>
                    ))}
                </ol>
            )}

            {zoom && (
                <div role="dialog" aria-modal="true" aria-label={t('history.open_photo')} className="fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-4" onClick={() => setZoom(null)}>
                    <img src={zoom} alt="" className="max-h-full max-w-full rounded" />
                </div>
            )}
        </section>
    );
}

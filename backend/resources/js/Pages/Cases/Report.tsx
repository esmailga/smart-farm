import { Link, useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { Alert, Button, SelectField, TextArea } from '../../Components/ui';
import AppLayout from '../../Layouts/AppLayout';
import { formatNumber } from '../../lib/format';
import { shrinkImage } from '../../lib/shrinkImage';
import { useTranslation } from '../../lib/i18n';
import type { FarmRef, Labelled, SymptomGroup } from '../../types/health';

interface Props {
    farm: FarmRef;
    plants: { id: string; tag_code: string }[];
    /** Banana mats: stems the problem can be named on. */
    stems?: { value: string; label: string }[];
    land_unit_id: string | null;
    units: { id: string; name: string; type_label: string }[];
    crop: { name: string } | null;
    symptom_groups: SymptomGroup[];
    severities: Labelled[];
    limits: { photos: number; photo_mb: number; photo_side: number };
    urls: { store: string; back: string };
}

interface ReportForm {
    target: 'plants' | 'area';
    plant_ids: string[];
    land_unit_id: string;
    symptom_ids: string[];
    stem_ids: string[];
    severity: string;
    urgent: boolean;
    description: string;
    photos: File[];
}

/** Report a plant problem from the phone: photos, what is seen, how bad. */
export default function CaseReport({ farm, plants, stems = [], land_unit_id, units, crop, symptom_groups, severities, limits, urls }: Props) {
    const { t, locale } = useTranslation();
    const [showAll, setShowAll] = useState(false);
    const [preparing, setPreparing] = useState(false);
    const [photoError, setPhotoError] = useState<string | null>(null);
    const form = useForm<ReportForm>({
        target: plants.length > 0 ? 'plants' : 'area',
        plant_ids: plants.map((p) => p.id),
        land_unit_id: land_unit_id ?? '',
        symptom_ids: [],
        stem_ids: [],
        severity: 'moderate',
        urgent: false,
        description: '',
        photos: [],
    });
    const errors = form.errors as Record<string, string | undefined>;
    const hasHidden = symptom_groups.some((g) => g.symptoms.some((s) => !s.likely));

    const toggle = (id: string) =>
        form.setData('symptom_ids', form.data.symptom_ids.includes(id) ? form.data.symptom_ids.filter((s) => s !== id) : [...form.data.symptom_ids, id]);

    const pickPhotos = async (files: FileList | null) => {
        const picked = Array.from(files ?? []);
        setPreparing(true);
        const list = await Promise.all(picked.slice(0, limits.photos).map((file) => shrinkImage(file, limits.photo_side)));
        setPreparing(false);
        if (picked.length > limits.photos) setPhotoError(t('history.too_many_photos', { count: limits.photos }));
        else if (list.some((f) => f.size > limits.photo_mb * 1024 * 1024)) setPhotoError(t('history.photo_too_big', { mb: limits.photo_mb }));
        else setPhotoError(null);
        form.setData('photos', list);
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(urls.store, { forceFormData: true });
    };

    const photoErrors = Object.entries(errors).filter(([key]) => key.startsWith('photos')).map(([, message]) => message);

    return (
        <AppLayout title={t('cases.report_title')}>
            <nav className="text-sm text-stone-500">
                <Link href={farm.map_url} className="hover:underline">
                    <bdi>{farm.name}</bdi>
                </Link>
                <span className="mx-1">›</span>
                <Link href={farm.cases_url} className="hover:underline">
                    {t('cases.title')}
                </Link>
            </nav>
            <h1 className="mt-3 text-2xl font-semibold">{t('cases.report_title')}</h1>
            <p className="mt-1 text-sm text-stone-600">{t('cases.report_intro')}</p>

            <form onSubmit={submit} className="mt-5 max-w-2xl space-y-6">
                <section className="rounded-xl border border-stone-200 bg-white p-4">
                    <h2 className="text-sm font-semibold text-stone-700">{t('cases.where')}</h2>
                    {form.data.target === 'plants' ? (
                        <div className="mt-2 text-sm">
                            <p>{t('cases.plants_count', { count: formatNumber(plants.length, locale) })}</p>
                            <p className="mt-1 flex flex-wrap gap-1" dir="ltr">
                                {plants.slice(0, 30).map((p) => (
                                    <span key={p.id} className="rounded bg-stone-100 px-1.5 py-0.5 font-mono text-xs">
                                        {p.tag_code}
                                    </span>
                                ))}
                                {plants.length > 30 && <span className="text-xs text-stone-500">…</span>}
                            </p>
                            {crop && <p className="mt-1 text-stone-600">{t('cases.crop', { crop: crop.name })}</p>}
                            {stems.length > 0 && (
                                <fieldset className="mt-3">
                                    <legend className="text-sm font-medium text-stone-700">{t('stems.affected')}</legend>
                                    <p className="text-xs text-stone-500">{t('stems.affected_hint')}</p>
                                    <div className="mt-1 grid gap-1 sm:grid-cols-2">
                                        {stems.map((stem) => (
                                            <label key={stem.value} className="flex items-center gap-2 text-sm">
                                                <input
                                                    type="checkbox"
                                                    checked={form.data.stem_ids.includes(stem.value)}
                                                    onChange={() =>
                                                        form.setData('stem_ids', form.data.stem_ids.includes(stem.value) ? form.data.stem_ids.filter((id) => id !== stem.value) : [...form.data.stem_ids, stem.value])
                                                    }
                                                />
                                                <bdi>{stem.label}</bdi>
                                            </label>
                                        ))}
                                    </div>
                                    {errors.stem_ids && <p className="mt-1 text-sm text-red-600">{errors.stem_ids}</p>}
                                </fieldset>
                            )}
                        </div>
                    ) : (
                        <div className="mt-2">
                            <SelectField label={t('cases.area')} value={form.data.land_unit_id} onChange={(e) => form.setData('land_unit_id', e.target.value)} error={errors.land_unit_id} required>
                                <option value="">{t('cases.pick_area')}</option>
                                {units.map((u) => (
                                    <option key={u.id} value={u.id}>
                                        {u.name} · {u.type_label}
                                    </option>
                                ))}
                            </SelectField>
                        </div>
                    )}
                    {errors.plant_ids && <p className="mt-1 text-sm text-red-600">{errors.plant_ids}</p>}
                </section>

                <section className="rounded-xl border border-stone-200 bg-white p-4">
                    <h2 className="text-sm font-semibold text-stone-700">{t('cases.photos')}</h2>
                    <p className="mt-1 text-xs text-stone-500">{t('cases.photos_hint', { count: limits.photos })}</p>
                    <input type="file" accept="image/jpeg,image/png,image/webp" multiple onChange={(e) => void pickPhotos(e.target.files)} className="mt-2 block w-full text-sm" aria-label={t('cases.photos')} />
                    {form.data.photos.length > 0 && <p className="mt-1 text-xs text-stone-600">{t('cases.photos_chosen', { count: form.data.photos.length })}</p>}
                    {(photoError || photoErrors.length > 0) && <p className="mt-1 text-sm text-red-600">{photoError ?? photoErrors[0]}</p>}
                </section>

                <section className="rounded-xl border border-stone-200 bg-white p-4">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h2 className="text-sm font-semibold text-stone-700">{t('cases.what_you_see')}</h2>
                        {hasHidden && (
                            <button type="button" onClick={() => setShowAll(!showAll)} className="text-xs font-medium text-green-700 hover:underline">
                                {showAll ? t('cases.show_likely') : t('cases.show_all')}
                            </button>
                        )}
                    </div>
                    <div className="mt-2 space-y-4">
                        {symptom_groups.map((group) => {
                            const items = group.symptoms.filter((s) => showAll || s.likely || form.data.symptom_ids.includes(s.id));
                            if (items.length === 0) return null;
                            return (
                                <fieldset key={group.part}>
                                    <legend className="text-xs font-semibold uppercase text-stone-500">{group.part}</legend>
                                    <div className="mt-1 grid gap-1 sm:grid-cols-2">
                                        {items.map((s) => (
                                            <label key={s.id} className="flex items-start gap-2 rounded-md p-1.5 text-sm hover:bg-stone-50">
                                                <input type="checkbox" className="mt-0.5" checked={form.data.symptom_ids.includes(s.id)} onChange={() => toggle(s.id)} />
                                                <span>{s.name}</span>
                                            </label>
                                        ))}
                                    </div>
                                </fieldset>
                            );
                        })}
                    </div>
                    {errors.symptom_ids && <p className="mt-2 text-sm text-red-600">{errors.symptom_ids}</p>}
                </section>

                <section className="space-y-4 rounded-xl border border-stone-200 bg-white p-4">
                    <fieldset>
                        <legend className="text-sm font-semibold text-stone-700">{t('cases.how_bad')}</legend>
                        <div className="mt-2 flex flex-wrap gap-2">
                            {severities.map((s) => (
                                <label key={s.value} className={`cursor-pointer rounded-md border px-3 py-1.5 text-sm ${form.data.severity === s.value ? 'border-green-700 bg-green-50 font-medium' : 'border-stone-300'}`}>
                                    <input type="radio" name="severity" value={s.value} checked={form.data.severity === s.value} onChange={() => form.setData('severity', s.value)} className="sr-only" />
                                    {s.label}
                                </label>
                            ))}
                        </div>
                    </fieldset>
                    <label className="flex items-center gap-2 text-sm">
                        <input type="checkbox" checked={form.data.urgent} onChange={(e) => form.setData('urgent', e.target.checked)} />
                        {t('cases.mark_urgent')}
                    </label>
                    <TextArea label={t('cases.description')} hint={t('cases.description_hint')} value={form.data.description} onChange={(e) => form.setData('description', e.target.value)} error={errors.description} maxLength={5000} />
                </section>

                {Object.keys(errors).length > 0 && <Alert>{t('cases.fix_errors')}</Alert>}
                <div className="flex gap-2">
                    <Button type="submit" variant="primary" disabled={form.processing || preparing || !!photoError}>
                        {form.processing ? t('common.saving') : t('cases.send_report')}
                    </Button>
                    <Link href={urls.back} className="inline-flex items-center rounded-md px-3 py-1.5 text-sm text-stone-700 hover:bg-stone-100">
                        {t('common.cancel')}
                    </Link>
                </div>
            </form>
        </AppLayout>
    );
}

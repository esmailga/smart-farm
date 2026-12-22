import { Link, useForm } from '@inertiajs/react';
import { lazy, Suspense, useState } from 'react';
import type { SamplePoint } from '../../Components/samples/SampleMap';
import { Alert, Button, SelectField, TextArea, TextField } from '../../Components/ui';
import AppLayout from '../../Layouts/AppLayout';
import { formatDate, formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';
import type { Geometry, MapConfig } from '../../types/farm';

const SampleMap = lazy(() => import('../../Components/samples/SampleMap'));

interface Props {
    farm: { id: string; name: string; map_url: string };
    sample: {
        kind: 'soil' | 'water' | 'leaf';
        kind_label: string;
        place: string;
        crop: string | null;
        due_on: string | null;
        instructions: string;
        sampled_on: string | null;
        sampled_by: string | null;
        depth_from_cm: number | null;
        depth_to_cm: number | null;
        spots: number | null;
        lab_name: string | null;
        notes: string | null;
        points: SamplePoint[];
    };
    area: Geometry | null;
    checks: { key: string; label: string; answer: string | null; options: { value: string; label: string }[] }[];
    map: MapConfig;
    today: string;
    max_points: number;
    can_record: boolean;
    urls: { store: string; test: string | null };
}

/** Taking a soil, water or leaf sample: the steps, the spots on the map, and recording it. */
export default function SampleShow({ farm, sample, area, checks, map, today, max_points, can_record, urls }: Props) {
    const { t, locale } = useTranslation();
    const [locating, setLocating] = useState(false);
    const [locationFailed, setLocationFailed] = useState(false);
    const form = useForm({
        sampled_on: today,
        depth_from_cm: sample.depth_from_cm?.toString() ?? '',
        depth_to_cm: sample.depth_to_cm?.toString() ?? '',
        spots: sample.spots?.toString() ?? '',
        lab_name: sample.lab_name ?? '',
        notes: sample.notes ?? '',
        field_check: Object.fromEntries(checks.map((c) => [c.key, c.answer ?? ''])) as Record<string, string>,
        points: sample.points,
    });
    const errors = form.errors as Record<string, string | undefined>;
    const section = 'rounded-xl border border-stone-200 bg-white p-4';
    const mixed = sample.kind !== 'water';
    const points = can_record ? form.data.points : sample.points;
    const full = points.length >= max_points;

    const addPoint = (point: SamplePoint) => form.setData((data) => (data.points.length >= max_points ? data : { ...data, points: [...data.points, point] }));

    const addHere = () => {
        setLocationFailed(false);
        if (!('geolocation' in navigator)) {
            setLocationFailed(true);
            return;
        }
        setLocating(true);
        navigator.geolocation.getCurrentPosition(
            (position) => {
                setLocating(false);
                addPoint({ lng: position.coords.longitude, lat: position.coords.latitude });
            },
            () => {
                setLocating(false);
                setLocationFailed(true);
            },
            { enableHighAccuracy: true, timeout: 15000 },
        );
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post(urls.store, { preserveScroll: true });
    };

    return (
        <AppLayout title={t('samples.title', { kind: sample.kind_label })}>
            <nav className="text-sm text-stone-500">
                <Link href={farm.map_url} className="hover:underline">
                    <bdi>{farm.name}</bdi>
                </Link>
            </nav>
            <div className="mt-3 flex flex-wrap items-center gap-2">
                <h1 className="text-2xl font-semibold">
                    {t('samples.title', { kind: sample.kind_label })} · <bdi>{sample.place}</bdi>
                </h1>
                {urls.test && (
                    <a href={urls.test} className="ms-auto text-sm font-medium text-green-700 hover:underline">
                        {t('samples.open_test')}
                    </a>
                )}
            </div>
            <p className="mt-1 text-sm text-stone-500">
                {[sample.crop, !sample.sampled_on && sample.due_on ? t('samples.due', { date: formatDate(sample.due_on, locale) }) : null].filter(Boolean).join(' · ')}
            </p>

            <div className="mt-4 grid gap-4 lg:grid-cols-2">
                <div className="space-y-4">
                    {sample.sampled_on ? (
                        <section className={section}>
                            <h2 className="font-semibold">{t('samples.recorded')}</h2>
                            <ul className="mt-2 space-y-1 text-sm text-stone-700">
                                <li>{t('samples.taken_on', { date: formatDate(sample.sampled_on, locale) })}</li>
                                {sample.sampled_by && <li>{t('samples.taken_by', { name: sample.sampled_by })}</li>}
                                {sample.depth_to_cm !== null && (
                                    <li>{t('samples.depth', { from: formatNumber(sample.depth_from_cm ?? 0, locale), to: formatNumber(sample.depth_to_cm, locale) })}</li>
                                )}
                                {sample.spots !== null && (
                                    <li>
                                        {t('samples.spots')}: {formatNumber(sample.spots, locale)}
                                    </li>
                                )}
                                {sample.notes && <li className="whitespace-pre-line">{sample.notes}</li>}
                            </ul>
                        </section>
                    ) : (
                        <section className={section}>
                            <h2 className="font-semibold">{t('samples.steps')}</h2>
                            <p className="mt-2 whitespace-pre-line text-sm leading-relaxed text-stone-700">{sample.instructions}</p>
                        </section>
                    )}

                    {mixed && (can_record || points.length > 0) && (
                        <section className={section}>
                            <h2 className="mb-2 font-semibold">{t('samples.spots_title')}</h2>
                            {can_record && <p className="-mt-1 mb-2 text-sm text-stone-600">{t('samples.mark_help')}</p>}
                            <Suspense fallback={<div className="h-72 rounded-lg bg-stone-100 sm:h-96" />}>
                                <SampleMap config={map} area={area} points={points} label={t('samples.map_label')} onAdd={can_record ? addPoint : undefined} />
                            </Suspense>
                            <div className="mt-2 flex flex-wrap items-center gap-2">
                                {can_record && (
                                    <Button onClick={addHere} disabled={locating || full}>
                                        {locating ? t('samples.locating') : t('samples.add_here')}
                                    </Button>
                                )}
                                {can_record && points.length > 0 && (
                                    <Button variant="ghost" onClick={() => form.setData((data) => ({ ...data, points: data.points.slice(0, -1) }))}>
                                        {t('samples.remove_last')}
                                    </Button>
                                )}
                                <span className="text-sm text-stone-600">{points.length > 0 ? t('samples.spots_count', { count: formatNumber(points.length, locale) }) : t('samples.optional')}</span>
                            </div>
                            {locationFailed && (
                                <div className="mt-2">
                                    <Alert>{t('samples.location_failed')}</Alert>
                                </div>
                            )}
                        </section>
                    )}
                </div>

                {can_record && (
                    <form onSubmit={submit} className={`${section} space-y-3 self-start`}>
                        <h2 className="font-semibold">{t('samples.record')}</h2>
                        <TextField label={t('samples.date')} type="date" max={today} value={form.data.sampled_on} onChange={(e) => form.setData('sampled_on', e.target.value)} error={errors.sampled_on} required />
                        {sample.kind === 'soil' && (
                            <div className="grid grid-cols-2 gap-3">
                                <TextField label={t('samples.depth_from')} type="number" min={0} max={500} inputMode="numeric" value={form.data.depth_from_cm} onChange={(e) => form.setData('depth_from_cm', e.target.value)} error={errors.depth_from_cm} />
                                <TextField label={t('samples.depth_to')} type="number" min={1} max={500} inputMode="numeric" value={form.data.depth_to_cm} onChange={(e) => form.setData('depth_to_cm', e.target.value)} error={errors.depth_to_cm} />
                            </div>
                        )}
                        {mixed && (
                            <TextField label={t('samples.spots')} type="number" min={1} max={500} inputMode="numeric" value={form.data.spots} onChange={(e) => form.setData('spots', e.target.value)} error={errors.spots} />
                        )}
                        <TextField label={t('samples.lab')} maxLength={255} value={form.data.lab_name} onChange={(e) => form.setData('lab_name', e.target.value)} error={errors.lab_name} />
                        {checks.length > 0 && (
                            <fieldset className="space-y-3">
                                <legend className="text-sm font-semibold text-stone-700">{t('samples.checks')}</legend>
                                {checks.map((check) => (
                                    <SelectField key={check.key} label={check.label} value={form.data.field_check[check.key] ?? ''} onChange={(e) => form.setData('field_check', { ...form.data.field_check, [check.key]: e.target.value })}>
                                        <option value="">—</option>
                                        {check.options.map((o) => (
                                            <option key={o.value} value={o.value}>
                                                {o.label}
                                            </option>
                                        ))}
                                    </SelectField>
                                ))}
                            </fieldset>
                        )}
                        <TextArea label={t('samples.notes')} value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} error={errors.notes} maxLength={5000} />
                        {errors.points && <Alert>{errors.points}</Alert>}
                        <Button type="submit" variant="primary" disabled={form.processing}>
                            {form.processing ? t('common.saving') : t('samples.save')}
                        </Button>
                    </form>
                )}
            </div>
        </AppLayout>
    );
}

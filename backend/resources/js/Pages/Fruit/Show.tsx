import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { Alert, Button, SelectField, TextArea, TextField } from '../../Components/ui';
import type { FruitRow } from '../../Components/plant/PlantFruit';
import AppLayout from '../../Layouts/AppLayout';
import { formatDate, formatNumber } from '../../lib/format';
import { HttpError, http } from '../../lib/http';
import { shrinkImage } from '../../lib/shrinkImage';
import { useTranslation } from '../../lib/i18n';

interface Measurement {
    id: string;
    measured_on: string;
    diameter_mm: number | null;
    length_mm: number | null;
    weight_g: number | null;
    colour: string | null;
    brix: number | null;
    defects: string | null;
    notes: string | null;
    photo_url: string | null;
    by: string | null;
}

interface Option {
    value: string;
    label: string;
}

interface Props {
    farm: { id: string; name: string; map_url: string; fruit_url: string };
    fruit: FruitRow;
    measurements: Measurement[];
    qrSvg: string;
    options: { colours: Option[]; statuses: Option[] };
    can: { record: boolean };
    urls: { measure: string; status: string; labels: string };
    limits: { photo_mb: number; photo_side: number };
}

const today = () => new Date().toISOString().slice(0, 10);
const EMPTY = { measured_on: today(), diameter_mm: '', length_mm: '', weight_g: '', colour: '', brix: '', defects: '', notes: '' };

/** A tagged sample fruit: what a scanned fruit tag opens, with its measurements over time. */
export default function FruitShow({ farm, fruit, measurements, qrSvg, options, can, urls, limits }: Props) {
    const { t, locale } = useTranslation();
    const [form, setForm] = useState(EMPTY);
    const [photo, setPhoto] = useState<File | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const [notice, setNotice] = useState<string | null>(null);
    const set = (field: keyof typeof EMPTY, value: string) => setForm({ ...form, [field]: value });
    const num = (value: number | null, digits = 1) => (value === null ? '—' : formatNumber(value, locale, digits));

    const pickPhoto = async (file?: File) => {
        setBusy(true);
        const small = file ? await shrinkImage(file, limits.photo_side) : null;
        const tooBig = small !== null && small.size > limits.photo_mb * 1024 * 1024;
        setErrors(tooBig ? { photo: t('history.photo_too_big', { mb: limits.photo_mb }) } : {});
        setPhoto(tooBig ? null : small);
        setBusy(false);
    };

    const save = async () => {
        setBusy(true);
        setErrors({});
        const body = new FormData();
        Object.entries(form).forEach(([key, value]) => value !== '' && body.append(key, value));
        if (photo) body.append('photo', photo);
        try {
            await http.post(urls.measure, body);
            setForm({ ...EMPTY, measured_on: form.measured_on });
            setPhoto(null);
            setNotice(t('fruit.measurement_saved'));
            router.reload({ only: ['measurements', 'fruit'] });
        } catch (error) {
            if (error instanceof HttpError && error.status === 422) setErrors(error.fieldErrors());
        } finally {
            setBusy(false);
        }
    };

    const setStatus = async (status: string) => {
        await http.patch(urls.status, { status });
        router.reload({ only: ['fruit'] });
    };

    return (
        <AppLayout title={t('fruit.card_title', { tag: fruit.tag_code })}>
            <nav className="text-sm text-stone-500">
                <Link href={farm.map_url} className="hover:underline">
                    <bdi>{farm.name}</bdi>
                </Link>
                <span className="mx-1">›</span>
                <Link href={farm.fruit_url} className="hover:underline">
                    {t('fruit.page_heading')}
                </Link>
            </nav>
            <div className="mt-4 grid gap-6 md:grid-cols-[1fr_14rem]">
                <section className="rounded-xl border border-stone-200 bg-white p-5">
                    <p className="text-sm text-stone-500">{t('fruit.sample_fruit')}</p>
                    <h1 className="text-2xl font-semibold" dir="ltr">
                        <span className="inline-block">{fruit.tag_code}</span>
                    </h1>
                    <dl className="mt-3 divide-y divide-stone-100 text-sm">
                        <div className="flex justify-between py-1.5">
                            <dt className="text-stone-500">{t('fruit.plant')}</dt>
                            <dd>
                                {fruit.plant ? (
                                    <Link href={fruit.plant.url} className="font-mono text-green-800 hover:underline" dir="ltr">
                                        {fruit.plant.tag_code}
                                    </Link>
                                ) : (
                                    '—'
                                )}
                            </dd>
                        </div>
                        <div className="flex justify-between py-1.5">
                            <dt className="text-stone-500">{t('fruit.position')}</dt>
                            <dd>{fruit.position ?? '—'}</dd>
                        </div>
                        <div className="flex justify-between py-1.5">
                            <dt className="text-stone-500">{t('fruit.status')}</dt>
                            <dd>
                                {can.record ? (
                                    <select aria-label={t('fruit.status')} className="rounded-md border border-stone-300 px-2 py-1 text-sm" value={fruit.status} onChange={(e) => setStatus(e.target.value)}>
                                        {options.statuses.map((s) => (
                                            <option key={s.value} value={s.value}>
                                                {s.label}
                                            </option>
                                        ))}
                                    </select>
                                ) : (
                                    fruit.status_label
                                )}
                                {fruit.status_on && <span className="ms-1 text-stone-500">· {formatDate(fruit.status_on, locale)}</span>}
                            </dd>
                        </div>
                    </dl>

                    {can.record && fruit.status === 'growing' && (
                        <div className="mt-5 rounded-lg border border-stone-200 p-3">
                            <h2 className="font-medium">{t('fruit.measure_title')}</h2>
                            {notice && <Alert tone="success">{notice}</Alert>}
                            {errors.measurement && <Alert>{errors.measurement}</Alert>}
                            <div className="mt-2 grid gap-2 sm:grid-cols-3">
                                <TextField label={t('fruit.measured_on')} type="date" max={today()} value={form.measured_on} onChange={(e) => set('measured_on', e.target.value)} error={errors.measured_on} />
                                <TextField label={t('fruit.diameter_mm')} type="number" min={0} step="any" inputMode="decimal" value={form.diameter_mm} onChange={(e) => set('diameter_mm', e.target.value)} error={errors.diameter_mm} />
                                <TextField label={t('fruit.length_mm')} type="number" min={0} step="any" inputMode="decimal" value={form.length_mm} onChange={(e) => set('length_mm', e.target.value)} error={errors.length_mm} />
                                <TextField label={t('fruit.weight_g')} type="number" min={0} step="any" inputMode="decimal" value={form.weight_g} onChange={(e) => set('weight_g', e.target.value)} error={errors.weight_g} />
                                <TextField label={t('fruit.brix')} type="number" min={0} max={100} step="any" inputMode="decimal" value={form.brix} onChange={(e) => set('brix', e.target.value)} error={errors.brix} />
                                <SelectField label={t('fruit.colour')} value={form.colour} onChange={(e) => set('colour', e.target.value)} error={errors.colour}>
                                    <option value="">—</option>
                                    {options.colours.map((c) => (
                                        <option key={c.value} value={c.value}>
                                            {c.label}
                                        </option>
                                    ))}
                                </SelectField>
                            </div>
                            <TextArea label={t('fruit.defects')} value={form.defects} onChange={(e) => set('defects', e.target.value)} error={errors.defects} maxLength={2000} />
                            <label className="mt-2 block text-sm">
                                <span className="font-medium text-stone-700">{t('fruit.photo')}</span>
                                <input type="file" accept="image/jpeg,image/png,image/webp" capture="environment" className="mt-1 block w-full text-sm" onChange={(e) => void pickPhoto(e.target.files?.[0])} />
                                {errors.photo && <span className="text-xs text-red-700">{errors.photo}</span>}
                            </label>
                            <Button variant="primary" className="mt-3" onClick={save} disabled={busy}>
                                {busy ? t('common.saving') : t('fruit.save_measurement')}
                            </Button>
                        </div>
                    )}

                    <h2 className="mt-6 text-lg font-semibold">{t('fruit.measurements')}</h2>
                    {measurements.length === 0 ? (
                        <p className="text-sm text-stone-500">{t('fruit.not_measured')}</p>
                    ) : (
                        <div className="mt-2 overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead className="text-stone-500">
                                    <tr>
                                        <th className="px-2 py-1 text-start font-medium">{t('fruit.measured_on')}</th>
                                        <th className="px-2 py-1 text-start font-medium">{t('fruit.diameter_mm')}</th>
                                        <th className="px-2 py-1 text-start font-medium">{t('fruit.length_mm')}</th>
                                        <th className="px-2 py-1 text-start font-medium">{t('fruit.weight_g')}</th>
                                        <th className="px-2 py-1 text-start font-medium">{t('fruit.brix')}</th>
                                        <th className="px-2 py-1 text-start font-medium">{t('fruit.colour')}</th>
                                        <th className="px-2 py-1 text-start font-medium">{t('fruit.defects')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-stone-100">
                                    {measurements.map((m) => (
                                        <tr key={m.id} className="align-top">
                                            <td className="whitespace-nowrap px-2 py-1">{formatDate(m.measured_on, locale)}</td>
                                            <td className="px-2 py-1">{num(m.diameter_mm)}</td>
                                            <td className="px-2 py-1">{num(m.length_mm)}</td>
                                            <td className="px-2 py-1">{num(m.weight_g)}</td>
                                            <td className="px-2 py-1">{num(m.brix)}</td>
                                            <td className="px-2 py-1">{m.colour ?? '—'}</td>
                                            <td className="px-2 py-1">
                                                {m.defects ?? '—'}
                                                {m.photo_url && (
                                                    <a href={m.photo_url} target="_blank" rel="noreferrer" className="ms-1 text-green-700 underline">
                                                        {t('fruit.view_photo')}
                                                    </a>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>
                <aside className="space-y-3">
                    <div className="rounded-xl border border-stone-200 bg-white p-4 text-center">
                        <div className="mx-auto w-40 [&_svg]:h-auto [&_svg]:w-full" dangerouslySetInnerHTML={{ __html: qrSvg }} />
                        <p className="mt-2 font-mono text-sm font-semibold" dir="ltr">
                            {fruit.tag_code}
                        </p>
                    </div>
                    <a href={urls.labels} className="block rounded-md border border-stone-300 bg-white px-3 py-2 text-center text-sm font-medium hover:bg-stone-50">
                        {t('fruit.print_label')}
                    </a>
                </aside>
            </div>
        </AppLayout>
    );
}

import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { CropIcon } from '../../Components/CropIcon';
import { Alert, Button, SelectField, TextArea, TextField } from '../../Components/ui';
import AppLayout from '../../Layouts/AppLayout';
import { formatDate, formatDateTime, formatNumber } from '../../lib/format';
import { HttpError, http } from '../../lib/http';
import { useTranslation } from '../../lib/i18n';
import { useToday } from '../../lib/today';

interface Option {
    value: string;
    label: string;
}

interface Props {
    farm: { id: string; name: string; map_url: string; harvests_url: string };
    lot: { id: string; code: string; grade: string | null; quantity: number; unit: string; unit_symbol: string; kg: number; remaining_kg: number; warehouse: string };
    harvest: {
        harvested_on: string;
        crop: { code: string | null; name: string; image_url: string | null } | null;
        variety: string | null;
        land_unit: string | null;
        plant_count: number;
        cut_number: number | null;
        cancelled: boolean;
        cancel_reason: string | null;
        notes: string | null;
    };
    plants: { tag_code: string; row_no: number | null; position_no: number | null; url: string }[];
    movements: { id: string; type: string; in: boolean; quantity: number; unit: string; kg: number; occurred_at: string; counterparty: string | null; total_price: number | null; currency: string; notes: string | null }[];
    options: { out_types: Option[]; units: Option[] };
    can: { move: boolean; correct: boolean };
    urls: { out: string; correct: string };
}


/** One harvest lot: where it came from (area, plants) and where it went (sold, spoiled, used). */
export default function LotShow({ farm, lot, harvest, plants, movements, options, can, urls }: Props) {
    const { t, locale } = useTranslation();
    const today = useToday();
    const [out, setOut] = useState({ type: options.out_types[0]?.value ?? 'sale', quantity: '', unit: 'kg', occurred_at: today(), counterparty: '', total_price: '', notes: '' });
    const [correction, setCorrection] = useState({ quantity: String(lot.quantity), unit: lot.unit, reason: '' });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<string | null>(null);
    const [mode, setMode] = useState<'out' | 'correct' | null>(null);
    const kg = (value: number) => t('harvest.kg', { value: formatNumber(value, locale, 2) });

    const submit = async (url: string, body: Record<string, unknown>, message: string) => {
        setErrors({});
        try {
            await http.post(url, body);
            setNotice(message);
            setMode(null);
            router.reload();
        } catch (error) {
            if (error instanceof HttpError && error.status === 422) setErrors(error.fieldErrors());
        }
    };

    return (
        <AppLayout title={t('lot.title', { code: lot.code })}>
            <nav className="sf-crumbs text-sm text-stone-500">
                <Link href={farm.map_url} className="hover:underline">
                    <bdi>{farm.name}</bdi>
                </Link>
                <span className="mx-1">›</span>
                <Link href={farm.harvests_url} className="hover:underline">
                    {t('harvest.list_heading')}
                </Link>
            </nav>
            <h1 className="mt-2 text-2xl font-semibold">
                {t('lot.heading')}{' '}
                <span className="font-mono" dir="ltr">
                    {lot.code}
                </span>
            </h1>
            {harvest.cancelled && <Alert>{t('lot.cancelled', { reason: harvest.cancel_reason ?? '' })}</Alert>}
            {notice && <Alert tone="success">{notice}</Alert>}

            <div className="mt-4 grid gap-4 md:grid-cols-2">
                <section className="rounded-lg border border-stone-200 bg-white p-4">
                    <h2 className="font-medium">{t('lot.came_from')}</h2>
                    <div className="mt-2 flex items-center gap-2">
                        <CropIcon code={harvest.crop?.code} src={harvest.crop?.image_url ?? null} label={harvest.crop?.name ?? ''} size={32} decorative />
                        <bdi className="font-medium">{[harvest.crop?.name, harvest.variety].filter(Boolean).join(' · ')}</bdi>
                    </div>
                    <dl className="mt-2 divide-y divide-stone-100 text-sm">
                        <div className="flex justify-between py-1">
                            <dt className="text-stone-500">{t('harvest.date')}</dt>
                            <dd>{formatDate(harvest.harvested_on, locale)}</dd>
                        </div>
                        <div className="flex justify-between py-1">
                            <dt className="text-stone-500">{t('plant.land_unit')}</dt>
                            <dd>
                                <bdi>{harvest.land_unit ?? t('common.none')}</bdi>
                            </dd>
                        </div>
                        {harvest.cut_number !== null && (
                            <div className="flex justify-between py-1">
                                <dt className="text-stone-500">{t('harvest.cut')}</dt>
                                <dd>{formatNumber(harvest.cut_number, locale)}</dd>
                            </div>
                        )}
                        <div className="flex justify-between py-1">
                            <dt className="text-stone-500">{t('harvest.grade')}</dt>
                            <dd>{lot.grade ?? t('harvest.no_grade')}</dd>
                        </div>
                        <div className="flex justify-between py-1">
                            <dt className="text-stone-500">{t('harvest.quantity')}</dt>
                            <dd>
                                {formatNumber(lot.quantity, locale, 2)} {lot.unit_symbol} ({kg(lot.kg)})
                            </dd>
                        </div>
                        <div className="flex justify-between py-1">
                            <dt className="text-stone-500">{t('harvest.warehouse')}</dt>
                            <dd>
                                <bdi>{lot.warehouse}</bdi>
                            </dd>
                        </div>
                        <div className="flex justify-between py-1">
                            <dt className="text-stone-500">{t('lot.remaining')}</dt>
                            <dd className="font-semibold">{kg(lot.remaining_kg)}</dd>
                        </div>
                    </dl>
                    {harvest.notes && <p className="mt-2 whitespace-pre-line text-sm text-stone-600">{harvest.notes}</p>}
                    <h3 className="mt-3 text-sm font-medium">{t('lot.plants', { count: formatNumber(harvest.plant_count, locale) })}</h3>
                    {plants.length === 0 ? (
                        <p className="text-sm text-stone-500">{t('lot.whole_area')}</p>
                    ) : (
                        <ul className="mt-1 flex flex-wrap gap-1.5 text-xs">
                            {plants.map((p) => (
                                <li key={p.tag_code}>
                                    <Link href={p.url} className="rounded bg-stone-100 px-1.5 py-0.5 font-mono hover:bg-stone-200" dir="ltr">
                                        {p.tag_code}
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>

                <section className="rounded-lg border border-stone-200 bg-white p-4">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h2 className="font-medium">{t('lot.went_to')}</h2>
                        <div className="flex gap-1.5">
                            {can.move && lot.remaining_kg > 0 && <Button onClick={() => setMode(mode === 'out' ? null : 'out')}>{t('lot.take_out')}</Button>}
                            {can.correct && <Button onClick={() => setMode(mode === 'correct' ? null : 'correct')}>{t('lot.correct')}</Button>}
                        </div>
                    </div>
                    {mode === 'out' && (
                        <div className="mt-2 grid gap-2 rounded-md border border-stone-200 p-3 sm:grid-cols-2">
                            <SelectField label={t('lot.out_type')} value={out.type} onChange={(e) => setOut({ ...out, type: e.target.value })} error={errors.type}>
                                {options.out_types.map((o) => (
                                    <option key={o.value} value={o.value}>
                                        {o.label}
                                    </option>
                                ))}
                            </SelectField>
                            <TextField label={t('harvest.date')} type="date" max={today()} value={out.occurred_at} onChange={(e) => setOut({ ...out, occurred_at: e.target.value })} error={errors.occurred_at} />
                            <TextField label={t('harvest.quantity')} type="number" min={0} step="any" inputMode="decimal" value={out.quantity} onChange={(e) => setOut({ ...out, quantity: e.target.value })} error={errors.quantity} />
                            <SelectField label={t('harvest.unit')} value={out.unit} onChange={(e) => setOut({ ...out, unit: e.target.value })} error={errors.unit}>
                                {options.units.map((u) => (
                                    <option key={u.value} value={u.value}>
                                        {u.label}
                                    </option>
                                ))}
                            </SelectField>
                            {out.type === 'sale' && (
                                <>
                                    <TextField label={t('lot.buyer')} value={out.counterparty} onChange={(e) => setOut({ ...out, counterparty: e.target.value })} error={errors.counterparty} />
                                    <TextField label={t('lot.total_price')} type="number" min={0} step="any" inputMode="decimal" value={out.total_price} onChange={(e) => setOut({ ...out, total_price: e.target.value })} error={errors.total_price} />
                                </>
                            )}
                            <div className="sm:col-span-2">
                                <TextArea label={t('plant.notes')} value={out.notes} onChange={(e) => setOut({ ...out, notes: e.target.value })} maxLength={2000} />
                                {errors.lot && <Alert>{errors.lot}</Alert>}
                                <Button
                                    variant="primary"
                                    className="mt-2"
                                    onClick={() =>
                                        submit(
                                            urls.out,
                                            { ...out, quantity: Number(out.quantity), total_price: out.total_price === '' ? null : Number(out.total_price), counterparty: out.counterparty || null, notes: out.notes || null },
                                            t('lot.out_saved'),
                                        )
                                    }
                                >
                                    {t('lot.save_out')}
                                </Button>
                            </div>
                        </div>
                    )}
                    {mode === 'correct' && (
                        <div className="mt-2 grid gap-2 rounded-md border border-stone-200 p-3 sm:grid-cols-2">
                            <p className="text-xs text-stone-500 sm:col-span-2">{t('lot.correct_help')}</p>
                            <TextField label={t('lot.actual_quantity')} type="number" min={0} step="any" inputMode="decimal" value={correction.quantity} onChange={(e) => setCorrection({ ...correction, quantity: e.target.value })} error={errors.quantity} />
                            <SelectField label={t('harvest.unit')} value={correction.unit} onChange={(e) => setCorrection({ ...correction, unit: e.target.value })} error={errors.unit}>
                                {options.units.map((u) => (
                                    <option key={u.value} value={u.value}>
                                        {u.label}
                                    </option>
                                ))}
                            </SelectField>
                            <div className="sm:col-span-2">
                                <TextField label={t('lot.reason')} value={correction.reason} onChange={(e) => setCorrection({ ...correction, reason: e.target.value })} />
                                {errors.lot && <Alert>{errors.lot}</Alert>}
                                <Button variant="primary" className="mt-2" onClick={() => submit(urls.correct, { ...correction, quantity: Number(correction.quantity), reason: correction.reason || null }, t('lot.corrected'))}>
                                    {t('lot.save_correction')}
                                </Button>
                            </div>
                        </div>
                    )}
                    <ul className="mt-3 divide-y divide-stone-100 text-sm">
                        {movements.map((m) => (
                            <li key={m.id} className="py-1.5">
                                <div className="flex justify-between gap-2">
                                    <span className="font-medium">{m.type}</span>
                                    <span className={m.in ? 'text-green-700' : 'text-red-700'}>
                                        {m.in ? '+' : '−'}
                                        {kg(m.kg)}
                                    </span>
                                </div>
                                <p className="text-xs text-stone-500">
                                    {formatDateTime(m.occurred_at, locale)}
                                    {m.counterparty && (
                                        <>
                                            {' · '}
                                            <bdi>{m.counterparty}</bdi>
                                        </>
                                    )}
                                    {m.total_price !== null && ` · ${formatNumber(m.total_price, locale, 2)} ${m.currency}`}
                                </p>
                                {m.notes && <p className="text-xs text-stone-600">{m.notes}</p>}
                            </li>
                        ))}
                    </ul>
                </section>
            </div>
        </AppLayout>
    );
}

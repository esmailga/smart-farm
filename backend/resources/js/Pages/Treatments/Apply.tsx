import { Link, useForm } from '@inertiajs/react';
import { Alert, Button, SelectField, TextArea, TextField } from '../../Components/ui';
import AppLayout from '../../Layouts/AppLayout';
import { formatDate, formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';
import { useToday } from '../../lib/today';

interface Option {
    value: string;
    label: string;
}

interface Line {
    id: string;
    name: string;
    active_ingredient: string | null;
    dose: string | null;
    method: string | null;
    notes: string | null;
    stocked: boolean;
    unit: string | null;
    units: Option[];
}

interface Props {
    farm: { id: string; name: string; map_url: string };
    case: { reference: string; url: string };
    prescription: {
        reference: string;
        signed_on: string | null;
        signed: string | null;
        instructions: string | null;
        safety_notes: string | null;
        pdf_url: string;
        phi_days: number | null;
        rei_hours: number | null;
    };
    application: {
        id: string;
        sequence: number;
        of: number;
        due_on: string;
        status: 'pending' | 'done' | 'cancelled';
        status_label: string;
        applied: string | null;
        used: { name: string | null; quantity: string }[];
    };
    lines: Line[];
    warehouses: Option[];
    can_record: boolean;
    urls: { store: string };
}

interface ApplyForm {
    applied_on: string;
    warehouse_id: string;
    notes: string;
    items: Record<string, { quantity: string; unit: string }>;
}


/** One application of a prescription: what to apply, and recording what was used. */
export default function TreatmentApply({ farm, case: c, prescription, application, lines, warehouses, can_record, urls }: Props) {
    const { t, locale } = useTranslation();
    const today = useToday();
    const stocked = lines.filter((l) => l.stocked);
    const form = useForm<ApplyForm>({
        applied_on: today(),
        warehouse_id: warehouses[0]?.value ?? '',
        notes: '',
        items: Object.fromEntries(stocked.map((l) => [l.id, { quantity: '', unit: l.unit ?? l.units[0]?.value ?? '' }])),
    });
    const errors = form.errors as Record<string, string | undefined>;
    const setItem = (id: string, field: 'quantity' | 'unit', value: string) => form.setData('items', { ...form.data.items, [id]: { ...form.data.items[id], [field]: value } });
    const section = 'rounded-xl border border-stone-200 bg-white p-4';

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post(urls.store, { preserveScroll: true });
    };

    return (
        <AppLayout title={t('treatment.title', { reference: prescription.reference })}>
            <nav className="sf-crumbs text-sm text-stone-500">
                <Link href={farm.map_url} className="hover:underline">
                    <bdi>{farm.name}</bdi>
                </Link>
                <span className="mx-1">›</span>
                <Link href={c.url} className="hover:underline">
                    {t('cases.case')} <span dir="ltr">{c.reference}</span>
                </Link>
            </nav>

            <div className="mt-3 flex flex-wrap items-center gap-2">
                <h1 className="text-2xl font-semibold">
                    {t('treatment.heading', { n: formatNumber(application.sequence, locale), of: formatNumber(application.of, locale) })}
                </h1>
                <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${application.status === 'done' ? 'bg-green-100 text-green-800' : application.status === 'cancelled' ? 'bg-stone-100 text-stone-600' : 'bg-amber-100 text-amber-800'}`}>
                    {application.status_label}
                </span>
                <a href={prescription.pdf_url} target="_blank" rel="noreferrer" className="ms-auto sf-link">
                    {t('treatment.pdf')}
                </a>
            </div>
            <p className="mt-1 text-sm text-stone-500">
                {t('treatment.due', { date: formatDate(application.due_on, locale) })}
                {prescription.signed && ` · ${prescription.signed}`}
            </p>

            <div className="mt-4 grid gap-4 lg:grid-cols-[1fr_20rem]">
                <div className="space-y-4">
                    <section className={section}>
                        <h2 className="font-semibold">{t('treatment.what_to_apply')}</h2>
                        <ul className="mt-2 divide-y divide-stone-100">
                            {lines.map((line) => (
                                <li key={line.id} className="py-2">
                                    <p className="font-medium">{line.name}</p>
                                    <p className="text-sm text-stone-600">{[line.active_ingredient, line.dose, line.method].filter(Boolean).join(' · ')}</p>
                                    {line.notes && <p className="text-xs text-stone-500">{line.notes}</p>}
                                </li>
                            ))}
                        </ul>
                        {prescription.instructions && <p className="mt-2 whitespace-pre-line text-sm text-stone-700">{prescription.instructions}</p>}
                    </section>

                    {application.status === 'done' && (
                        <section className={section}>
                            <h2 className="font-semibold">{t('treatment.recorded')}</h2>
                            {application.applied && <p className="mt-1 text-sm text-stone-600">{application.applied}</p>}
                            <ul className="mt-2 text-sm">
                                {application.used.map((u, i) => (
                                    <li key={i}>
                                        {u.name}: <bdi>{u.quantity}</bdi>
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}

                    {can_record && (
                        <form onSubmit={submit} className={`${section} space-y-3`}>
                            <h2 className="font-semibold">{t('treatment.record')}</h2>
                            {errors.application && <Alert>{errors.application}</Alert>}
                            <TextField label={t('treatment.applied_on')} type="date" min={prescription.signed_on ?? undefined} max={today()} value={form.data.applied_on} onChange={(e) => form.setData('applied_on', e.target.value)} error={errors.applied_on} required />
                            {stocked.length > 0 && (
                                <>
                                    {warehouses.length === 0 ? (
                                        <Alert tone="info">{t('treatment.no_warehouse')}</Alert>
                                    ) : (
                                        <SelectField label={t('treatment.warehouse')} value={form.data.warehouse_id} onChange={(e) => form.setData('warehouse_id', e.target.value)} error={errors.warehouse_id} required>
                                            {warehouses.map((w) => (
                                                <option key={w.value} value={w.value}>
                                                    {w.label}
                                                </option>
                                            ))}
                                        </SelectField>
                                    )}
                                    <fieldset className="space-y-2">
                                        <legend className="text-sm font-medium text-stone-700">{t('treatment.used')}</legend>
                                        {stocked.map((line) => (
                                            <div key={line.id} className="grid grid-cols-[1fr_6rem_9rem] items-start gap-2">
                                                <p className="pt-7 text-sm">{line.name}</p>
                                                <TextField
                                                    label={t('treatment.quantity')}
                                                    type="number"
                                                    min={0}
                                                    step="any"
                                                    inputMode="decimal"
                                                    value={form.data.items[line.id]?.quantity ?? ''}
                                                    onChange={(e) => setItem(line.id, 'quantity', e.target.value)}
                                                    error={errors[`items.${line.id}.quantity`]}
                                                    required
                                                />
                                                <SelectField label={t('treatment.unit')} value={form.data.items[line.id]?.unit ?? ''} onChange={(e) => setItem(line.id, 'unit', e.target.value)} error={errors[`items.${line.id}.unit`]}>
                                                    {line.units.map((u) => (
                                                        <option key={u.value} value={u.value}>
                                                            {u.label}
                                                        </option>
                                                    ))}
                                                </SelectField>
                                            </div>
                                        ))}
                                    </fieldset>
                                </>
                            )}
                            <TextArea label={t('treatment.notes')} value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} error={errors.notes} maxLength={2000} />
                            <Button type="submit" variant="primary" disabled={form.processing || (stocked.length > 0 && warehouses.length === 0)}>
                                {form.processing ? t('common.saving') : t('treatment.save')}
                            </Button>
                        </form>
                    )}
                </div>

                <aside className="space-y-4">
                    <section className="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">
                        <h2 className="font-semibold">{t('treatment.safety')}</h2>
                        <ul className="mt-2 list-disc space-y-1 ps-5">
                            {prescription.phi_days ? <li>{t('treatment.phi_rule', { days: formatNumber(prescription.phi_days, locale) })}</li> : null}
                            {prescription.rei_hours ? <li>{t('treatment.rei_rule', { hours: formatNumber(prescription.rei_hours, locale) })}</li> : null}
                            <li>{t('treatment.ppe_rule')}</li>
                        </ul>
                        {prescription.safety_notes && <p className="mt-2 whitespace-pre-line">{prescription.safety_notes}</p>}
                    </section>
                </aside>
            </div>
        </AppLayout>
    );
}

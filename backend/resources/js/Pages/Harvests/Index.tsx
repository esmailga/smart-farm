import { Link, router } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { CropIcon } from '../../Components/CropIcon';
import HarvestPlanForm, { type PlanFormOptions } from '../../Components/harvest/HarvestPlanForm';
import { Alert, Button, Modal, TextArea, TextField } from '../../Components/ui';
import AppLayout from '../../Layouts/AppLayout';
import { formatDate, formatNumber } from '../../lib/format';
import { HttpError, http } from '../../lib/http';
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
    cut_number: number | null;
    flush_trigger: string | null;
    cancelled: boolean;
    cancel_reason: string | null;
    cancel_url: string;
    planned: { planned_on: string; expected_kg: number | null } | null;
    lots: { id: string; url: string; code: string; grade: string | null; quantity: number; unit: string; kg: number; warehouse: string }[];
}

interface PlanRow {
    id: string;
    planned_on: string;
    land_unit: string | null;
    crop: CropRef | null;
    variety: string | null;
    expected_kg: number | null;
    expected_source: string;
    actual_kg: number | null;
    repeat_every_days: number | null;
    status: string;
    status_label: string;
    overdue: boolean;
    crew: string[];
    notes: string | null;
    urls: { cancel: string; task: string };
}

interface Props {
    farm: { id: string; name: string; map_url: string };
    period: { from: string; to: string };
    summary: { by_variety: boolean; crops: SummaryCrop[] };
    harvests: HarvestRow[];
    plans: PlanRow[];
    planForm: PlanFormOptions | null;
    can: { correct: boolean; plan: boolean };
    urls: { plans: string; yield: string; fruit: string | null };
}

/** The farm's harvests: plans to come, totals per crop and grade, then each harvest and its lots. */
export default function HarvestsIndex({ farm, period, summary, harvests, plans, planForm, can, urls }: Props) {
    const { t, locale } = useTranslation();
    const [from, setFrom] = useState(period.from);
    const [to, setTo] = useState(period.to);
    const [planning, setPlanning] = useState(false);
    const [cancelling, setCancelling] = useState<HarvestRow | null>(null);
    const [reason, setReason] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<string | null>(null);
    const kg = (value: number) => t('harvest.kg', { value: formatNumber(value, locale, 1) });

    const filter = (event: FormEvent) => {
        event.preventDefault();
        router.get(`/farms/${farm.id}/harvests`, { from, to }, { preserveScroll: true });
    };

    const cancelHarvest = async () => {
        if (!cancelling) return;
        setErrors({});
        try {
            await http.post(cancelling.cancel_url, { reason });
            setCancelling(null);
            setReason('');
            setNotice(t('harvest.cancelled_done'));
            router.reload();
        } catch (error) {
            if (error instanceof HttpError && error.status === 422) setErrors(error.fieldErrors());
        }
    };

    const cancelPlan = async (plan: PlanRow) => {
        if (!window.confirm(t('plan.confirm_cancel'))) return;
        await http.post(plan.urls.cancel);
        router.reload();
    };

    const openPlans = plans.filter((p) => p.status === 'planned');
    const pastPlans = plans.filter((p) => p.status !== 'planned');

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
            <div className="mt-2 flex flex-wrap items-center justify-between gap-2">
                <h1 className="text-2xl font-semibold">{t('harvest.list_heading')}</h1>
                <div className="flex flex-wrap gap-2 text-sm">
                    <Link href={urls.yield} className="rounded-md border border-stone-300 bg-white px-3 py-1.5 font-medium hover:bg-stone-50">
                        {t('yield.link')}
                    </Link>
                    {urls.fruit && (
                        <Link href={urls.fruit} className="rounded-md border border-stone-300 bg-white px-3 py-1.5 font-medium hover:bg-stone-50">
                            {t('fruit.page_link')}
                        </Link>
                    )}
                </div>
            </div>
            {notice && <Alert tone="success">{notice}</Alert>}

            <section className="mt-6" aria-labelledby="plans">
                <div className="flex items-center justify-between gap-2">
                    <h2 id="plans" className="text-lg font-medium">
                        {t('plan.heading')}
                    </h2>
                    {can.plan && planForm && (
                        <Button variant="primary" onClick={() => setPlanning(true)}>
                            {t('plan.add')}
                        </Button>
                    )}
                </div>
                {openPlans.length === 0 ? (
                    <p className="mt-2 text-sm text-stone-600">{t('plan.none')}</p>
                ) : (
                    <ul className="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        {openPlans.map((p) => (
                            <li key={p.id} className={`rounded-lg border bg-white p-4 ${p.overdue ? 'border-amber-300' : 'border-stone-200'}`}>
                                <div className="flex items-center gap-2">
                                    <CropIcon code={p.crop?.code} src={p.crop?.image_url ?? null} label={p.crop?.name ?? ''} size={28} decorative />
                                    <div>
                                        <p className="font-medium">
                                            <bdi>{[p.crop?.name, p.variety].filter(Boolean).join(' · ')}</bdi>
                                        </p>
                                        <p className="text-sm text-stone-500">
                                            <bdi>{p.land_unit ?? t('common.none')}</bdi>
                                        </p>
                                    </div>
                                </div>
                                <p className={`mt-2 text-sm ${p.overdue ? 'font-medium text-amber-800' : ''}`}>
                                    {formatDate(p.planned_on, locale)}
                                    {p.overdue && ` · ${t('plan.overdue')}`}
                                </p>
                                <p className="text-sm">
                                    {p.expected_kg !== null ? t('plan.expected', { kg: kg(p.expected_kg) }) : t('plan.no_expected')}
                                    {p.expected_source === 'fruit_count' && <span className="text-stone-500"> · {t('plan.from_count')}</span>}
                                </p>
                                {p.repeat_every_days && <p className="text-xs text-stone-500">{t('plan.repeats', { days: formatNumber(p.repeat_every_days, locale) })}</p>}
                                {p.crew.length > 0 && <p className="mt-1 text-xs text-stone-600">{t('plan.crew_list', { names: p.crew.join(locale === 'ar' ? '، ' : ', ') })}</p>}
                                {can.plan && (
                                    <Button variant="danger-ghost" className="mt-2" onClick={() => cancelPlan(p)}>
                                        {t('plan.cancel')}
                                    </Button>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
                {pastPlans.length > 0 && (
                    <details className="mt-3 text-sm">
                        <summary className="cursor-pointer text-stone-600">{t('plan.past', { count: formatNumber(pastPlans.length, locale) })}</summary>
                        <ul className="mt-2 divide-y divide-stone-100 rounded-lg border border-stone-200 bg-white">
                            {pastPlans.map((p) => (
                                <li key={p.id} className="flex flex-wrap justify-between gap-2 px-3 py-2">
                                    <span>
                                        {formatDate(p.planned_on, locale)} · <bdi>{p.land_unit}</bdi> · <bdi>{p.crop?.name}</bdi>
                                    </span>
                                    <span className="text-stone-600">
                                        {p.status_label}
                                        {p.expected_kg !== null && ` · ${t('plan.expected', { kg: kg(p.expected_kg) })}`}
                                        {p.actual_kg !== null && ` · ${t('plan.actual', { kg: kg(p.actual_kg) })}`}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </details>
                )}
            </section>

            <form onSubmit={filter} className="mt-8 flex flex-wrap items-end gap-3">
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
                                    {can.correct && <th className="px-3 py-2" />}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-stone-100">
                                {harvests.map((h) => (
                                    <tr key={h.id} className={`align-top ${h.cancelled ? 'bg-stone-50 text-stone-400' : ''}`}>
                                        <td className="whitespace-nowrap px-3 py-2">
                                            {formatDate(h.harvested_on, locale)}
                                            {h.cut_number !== null && <p className="text-xs text-stone-500">{t('harvest.cut_number', { number: formatNumber(h.cut_number, locale) })}</p>}
                                            {h.flush_trigger && <p className="text-xs text-stone-500">{h.flush_trigger}</p>}
                                            {h.cancelled && <p className="text-xs font-medium text-red-700">{t('harvest.cancelled')}</p>}
                                        </td>
                                        <td className="px-3 py-2">
                                            <span className="inline-flex items-center gap-2">
                                                <CropIcon code={h.crop?.code} src={h.crop?.image_url} label={h.crop?.name ?? ''} size={22} decorative />
                                                <bdi>{[h.crop?.name, h.variety].filter(Boolean).join(' · ')}</bdi>
                                            </span>
                                            {h.planned && (
                                                <p className="text-xs text-stone-500">
                                                    {t('harvest.from_plan', { date: formatDate(h.planned.planned_on, locale) })}
                                                    {h.planned.expected_kg !== null && ` · ${t('plan.expected', { kg: kg(h.planned.expected_kg) })}`}
                                                </p>
                                            )}
                                            {h.cancel_reason && <p className="text-xs">{h.cancel_reason}</p>}
                                        </td>
                                        <td className="px-3 py-2">{h.land_unit ? <bdi>{h.land_unit}</bdi> : t('common.none')}</td>
                                        <td className="px-3 py-2">{formatNumber(h.plant_count, locale)}</td>
                                        <td className="px-3 py-2">
                                            <ul className="space-y-0.5">
                                                {h.lots.map((lot) => (
                                                    <li key={lot.code}>
                                                        <Link href={lot.url} className="font-mono text-xs text-green-800 hover:underline" dir="ltr">
                                                            {lot.code}
                                                        </Link>{' '}
                                                        · {lot.grade ?? t('harvest.no_grade')} · {formatNumber(lot.quantity, locale, 2)} {lot.unit} · <bdi>{lot.warehouse}</bdi>
                                                    </li>
                                                ))}
                                            </ul>
                                        </td>
                                        {can.correct && (
                                            <td className="px-3 py-2 text-end">
                                                {!h.cancelled && (
                                                    <Button variant="danger-ghost" onClick={() => setCancelling(h)}>
                                                        {t('harvest.cancel')}
                                                    </Button>
                                                )}
                                            </td>
                                        )}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>
            )}

            {planning && planForm && (
                <HarvestPlanForm
                    url={urls.plans}
                    options={planForm}
                    onClose={() => setPlanning(false)}
                    onSaved={() => {
                        setPlanning(false);
                        setNotice(t('plan.saved'));
                        router.reload();
                    }}
                />
            )}

            {cancelling && (
                <Modal
                    open
                    onClose={() => setCancelling(null)}
                    title={t('harvest.cancel_title')}
                    footer={
                        <>
                            <Button onClick={() => setCancelling(null)}>{t('common.cancel')}</Button>
                            <Button variant="danger" onClick={cancelHarvest} disabled={reason.trim() === ''}>
                                {t('harvest.cancel_confirm')}
                            </Button>
                        </>
                    }
                >
                    <p className="text-sm text-stone-600">{t('harvest.cancel_help')}</p>
                    {errors.harvest && <Alert>{errors.harvest}</Alert>}
                    <TextArea label={t('harvest.cancel_reason')} value={reason} onChange={(e) => setReason(e.target.value)} error={errors.reason} maxLength={2000} />
                </Modal>
            )}
        </AppLayout>
    );
}

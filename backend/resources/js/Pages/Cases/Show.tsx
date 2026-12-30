import { Link } from '@inertiajs/react';
import { useState } from 'react';
import { SeverityBadge, StatusBadge, UrgentBadge } from '../../Components/health/CaseBadges';
import FieldHistory from '../../Components/health/FieldHistory';
import RequestVisitButton, { type VisitRequestConfig } from '../../Components/visits/RequestVisitButton';
import { Alert } from '../../Components/ui';
import AppLayout from '../../Layouts/AppLayout';
import { formatDate, formatDateTime, formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';
import type { CaseDetail, CasePhoto, CaseSymptom, FarmRef, HistoryCategory } from '../../types/health';

interface Props {
    farm: FarmRef;
    case: CaseDetail;
    /** Null for people who only see their own reports. */
    history: HistoryCategory[] | null;
    panel_url: string | null;
    list_url: string;
    just_reported: boolean;
    visit_request: VisitRequestConfig | null;
}

function Photos({ photos, onZoom }: { photos: CasePhoto[]; onZoom: (url: string) => void }) {
    const { t } = useTranslation();
    if (photos.length === 0) return null;
    return (
        <div className="mt-2 flex flex-wrap gap-2">
            {photos.map((p, i) => (
                <button key={p.id} type="button" aria-label={`${t('history.open_photo')} ${i + 1}`} onClick={() => onZoom(p.url)} className="overflow-hidden rounded-md border border-stone-200">
                    <img src={p.url} alt="" loading="lazy" className="h-20 w-20 object-cover" />
                </button>
            ))}
        </div>
    );
}

function Symptoms({ symptoms }: { symptoms: CaseSymptom[] }) {
    if (symptoms.length === 0) return null;
    return (
        <ul className="mt-2 flex flex-wrap gap-1.5">
            {symptoms.map((s) => (
                <li key={s.id} className="rounded-full bg-amber-50 px-2 py-0.5 text-xs text-amber-900 ring-1 ring-amber-200">
                    {s.name}
                    {s.part && <span className="text-amber-700"> · {s.part}</span>}
                </li>
            ))}
        </ul>
    );
}

/** One case on the phone: what was reported, what the doctor found, and where it stands. */
export default function CaseShow({ farm, case: c, history, panel_url, list_url, just_reported, visit_request }: Props) {
    const { t, locale } = useTranslation();
    const [zoom, setZoom] = useState<string | null>(null);
    const section = 'rounded-xl border border-stone-200 bg-white p-4';

    return (
        <AppLayout title={t('cases.case_title', { reference: c.reference })}>
            <nav className="sf-crumbs text-sm text-stone-500">
                <Link href={farm.map_url} className="hover:underline">
                    <bdi>{farm.name}</bdi>
                </Link>
                <span className="mx-1">›</span>
                <Link href={list_url} className="hover:underline">
                    {t('cases.title')}
                </Link>
            </nav>

            {just_reported && (
                <div className="mt-3">
                    <Alert tone="success">{t('cases.reported', { reference: c.reference })}</Alert>
                </div>
            )}

            <div className="mt-3 flex flex-wrap items-center gap-2">
                <h1 className="text-2xl font-semibold">
                    {t('cases.case')} <span dir="ltr">{c.reference}</span>
                </h1>
                <StatusBadge status={c.status} />
                <SeverityBadge severity={c.severity} />
                {c.urgent && <UrgentBadge />}
                <div className="ms-auto flex flex-wrap items-center gap-2">
                    <RequestVisitButton config={visit_request} />
                    {panel_url && (
                        <a href={panel_url} className="rounded-md bg-green-700 sf-tap px-3 py-1.5 text-sm font-medium text-white hover:bg-green-800">
                            {t('cases.open_in_panel')}
                        </a>
                    )}
                </div>
            </div>

            <div className="mt-4 grid gap-4 md:grid-cols-[1fr_18rem]">
                <div className="space-y-4">
                    <section className={section}>
                        <h2 className="text-sm font-semibold text-stone-700">{t('cases.reported_heading')}</h2>
                        <p className="mt-1 text-xs text-stone-500">
                            {[c.opened_by?.name, formatDateTime(c.opened_at, locale), c.source].filter(Boolean).join(' · ')}
                        </p>
                        {c.description && <p className="mt-2 whitespace-pre-line text-sm">{c.description}</p>}
                        <Symptoms symptoms={c.reported_symptoms} />
                        <Photos photos={c.reported_photos} onZoom={setZoom} />
                    </section>

                    <section className={section}>
                        <h2 className="text-sm font-semibold text-stone-700">{t('cases.diagnoses')}</h2>
                        {c.diagnosis_list.length === 0 ? (
                            <p className="mt-1 text-sm text-stone-500">{t('cases.not_diagnosed')}</p>
                        ) : (
                            <ul className="mt-2 space-y-2">
                                {c.diagnosis_list.map((d) => (
                                    <li key={d.id} className={`text-sm ${d.status.value === 'ruled_out' ? 'text-stone-400 line-through' : ''}`}>
                                        <span className="font-medium">{d.condition}</span> · {d.status.label} · {t('cases.confidence', { value: d.confidence })}
                                        {d.notes && <p className="text-xs text-stone-600 no-underline">{d.notes}</p>}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>

                    {c.examinations.length > 0 && (
                        <section className={section}>
                            <h2 className="text-sm font-semibold text-stone-700">{t('cases.examinations')}</h2>
                            <ol className="mt-2 space-y-4">
                                {c.examinations.map((e) => (
                                    <li key={e.id} className="border-s-2 border-amber-400 ps-3">
                                        <p className="text-xs text-stone-500">
                                            {[formatDate(e.examined_on, locale), e.by?.name, e.severity, e.percent_affected !== null ? t('cases.percent_affected', { value: formatNumber(e.percent_affected, locale) }) : null]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </p>
                                        {e.notes && <p className="mt-1 whitespace-pre-line text-sm">{e.notes}</p>}
                                        <Symptoms symptoms={e.symptoms} />
                                        <Photos photos={e.photos} onZoom={setZoom} />
                                    </li>
                                ))}
                            </ol>
                        </section>
                    )}

                    {c.lab_samples.length > 0 && (
                        <section className={section}>
                            <h2 className="text-sm font-semibold text-stone-700">{t('cases.lab_samples')}</h2>
                            <ul className="mt-2 space-y-2 text-sm">
                                {c.lab_samples.map((s) => (
                                    <li key={s.id}>
                                        <span className="font-medium">{s.sample_type}</span> · {formatDate(s.collected_on, locale)}
                                        {s.lab_name && <> · <bdi>{s.lab_name}</bdi></>}
                                        <p className="text-xs text-stone-600">{s.result_on ? `${formatDate(s.result_on, locale)}: ${s.result ?? ''}` : t('cases.waiting_result')}</p>
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}
                    {history && <FieldHistory categories={history} />}
                </div>

                <aside className="space-y-4">
                    <section className={section}>
                        <dl className="space-y-2 text-sm">
                            <div>
                                <dt className="text-xs text-stone-500">{t('cases.where')}</dt>
                                <dd>{c.place ?? '—'}</dd>
                            </div>
                            {c.crop && (
                                <div>
                                    <dt className="text-xs text-stone-500">{t('crop.crop')}</dt>
                                    <dd>{c.crop.name}</dd>
                                </div>
                            )}
                            <div>
                                <dt className="text-xs text-stone-500">{t('cases.doctor')}</dt>
                                <dd>{c.doctor?.name ?? t('cases.no_doctor')}</dd>
                            </div>
                            {c.closed_at && (
                                <div>
                                    <dt className="text-xs text-stone-500">{t('cases.outcome')}</dt>
                                    <dd>
                                        {c.outcome} · {formatDate(c.closed_at, locale)}
                                        {c.closing_note && <p className="text-xs text-stone-600">{c.closing_note}</p>}
                                    </dd>
                                </div>
                            )}
                        </dl>
                    </section>
                    {c.plant_count > 0 && (
                        <section className={section}>
                            <h2 className="text-sm font-semibold text-stone-700">{t('cases.plants_count', { count: formatNumber(c.plant_count, locale) })}</h2>
                            <ul className="mt-2 flex flex-wrap gap-1" dir="ltr">
                                {c.plants.map((p) => (
                                    <li key={p.id}>
                                        <Link href={p.url} className="inline-flex min-h-10 items-center rounded bg-stone-100 px-2.5 font-mono text-sm hover:bg-stone-200 md:min-h-7">
                                            {p.tag_code}
                                        </Link>
                                    </li>
                                ))}
                                {c.plant_count > c.plants.length && <li className="text-xs text-stone-500">…</li>}
                            </ul>
                            {c.stems && c.stems.length > 0 && (
                                <>
                                    <h3 className="mt-3 text-xs font-semibold text-stone-600">{t('stems.affected')}</h3>
                                    <ul className="mt-1 flex flex-wrap gap-1">
                                        {c.stems.map((label) => (
                                            <li key={label} className="rounded bg-yellow-100 px-1.5 py-0.5 text-xs text-yellow-900">
                                                <bdi>{label}</bdi>
                                            </li>
                                        ))}
                                    </ul>
                                </>
                            )}
                        </section>
                    )}
                </aside>
            </div>

            {zoom && (
                <button type="button" onClick={() => setZoom(null)} className="fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-4" aria-label={t('common.close')}>
                    <img src={zoom} alt="" className="max-h-full max-w-full rounded" />
                </button>
            )}
        </AppLayout>
    );
}

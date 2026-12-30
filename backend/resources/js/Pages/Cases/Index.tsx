import { Link } from '@inertiajs/react';
import { CropIcon } from '../../Components/CropIcon';
import { SeverityBadge, StatusBadge, UrgentBadge } from '../../Components/health/CaseBadges';
import RequestVisitButton, { type VisitRequestConfig } from '../../Components/visits/RequestVisitButton';
import AppLayout from '../../Layouts/AppLayout';
import { formatDate, formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';
import type { CaseRow, FarmRef } from '../../types/health';

interface Props {
    farm: FarmRef;
    closed: boolean;
    mine_only: boolean;
    cases: CaseRow[];
    can: { report: boolean };
    visit_request: VisitRequestConfig | null;
}

/** The farm's plant health cases (workers see the problems they reported). */
export default function CasesIndex({ farm, closed, mine_only, cases, can, visit_request }: Props) {
    const { t, locale } = useTranslation();
    const tab = (active: boolean) => `rounded-md px-3 py-1.5 text-sm font-medium ${active ? 'bg-green-700 text-white' : 'text-stone-700 hover:bg-stone-100'}`;

    return (
        <AppLayout title={t('cases.list_title', { farm: farm.name })}>
            <nav className="sf-crumbs text-sm text-stone-500">
                <Link href="/farms" className="hover:underline">
                    {t('nav.farms')}
                </Link>
                <span className="mx-1">›</span>
                <Link href={farm.map_url} className="hover:underline">
                    <bdi>{farm.name}</bdi>
                </Link>
            </nav>
            <div className="mt-3 flex flex-wrap items-center justify-between gap-3">
                <h1 className="text-2xl font-semibold">{t('cases.title')}</h1>
                <div className="flex flex-wrap items-center gap-2">
                    <RequestVisitButton config={visit_request} />
                    {can.report && (
                        <Link href={`${farm.cases_url}/new`} className="rounded-md bg-green-700 sf-tap px-3 py-2 text-sm font-medium text-white hover:bg-green-800">
                            {t('cases.report_area')}
                        </Link>
                    )}
                </div>
            </div>
            {mine_only && <p className="mt-1 text-sm text-stone-500">{t('cases.mine_only')}</p>}

            <div className="mt-4 flex gap-1">
                <Link href={farm.cases_url} className={tab(!closed)}>
                    {t('cases.active')}
                </Link>
                <Link href={`${farm.cases_url}?closed=1`} className={tab(closed)}>
                    {t('cases.closed')}
                </Link>
            </div>

            {cases.length === 0 ? (
                <p className="mt-6 rounded-lg border border-dashed border-stone-300 p-6 text-center text-sm text-stone-500">{closed ? t('cases.none_closed') : t('cases.none_active')}</p>
            ) : (
                <ul className="mt-4 divide-y divide-stone-200 rounded-xl border border-stone-200 bg-white">
                    {cases.map((c) => (
                        <li key={c.id}>
                            <Link href={c.url} className="flex items-start gap-3 p-4 hover:bg-stone-50">
                                {c.crop ? <CropIcon code={c.crop.code} src={c.crop.image_url} label={c.crop.name} size={36} /> : <span className="h-9 w-9 shrink-0" />}
                                <div className="min-w-0 flex-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="font-semibold" dir="ltr">
                                            {c.reference}
                                        </span>
                                        <StatusBadge status={c.status} />
                                        <SeverityBadge severity={c.severity} />
                                        {c.urgent && <UrgentBadge />}
                                    </div>
                                    <p className="mt-1 text-sm text-stone-700">
                                        {c.diagnoses.length > 0 ? c.diagnoses.join(locale === 'ar' ? '، ' : ', ') : t('cases.not_diagnosed')}
                                    </p>
                                    <p className="mt-0.5 text-xs text-stone-500">
                                        {[
                                            formatDate(c.opened_at, locale),
                                            c.place,
                                            c.plant_count > 0 ? t('cases.plants_count', { count: formatNumber(c.plant_count, locale) }) : null,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </p>
                                </div>
                            </Link>
                        </li>
                    ))}
                </ul>
            )}
        </AppLayout>
    );
}

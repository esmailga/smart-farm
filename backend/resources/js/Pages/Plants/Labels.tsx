import { Head, Link } from '@inertiajs/react';
import { formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';

interface Label {
    id: string;
    tag_code: string;
    row_no: number | null;
    position_no: number | null;
    unit: string;
    svg: string;
}

interface Props {
    farm: { id: string; name: string; map_url: string };
    unitName: string | null;
    total: number;
    limit: number;
    labels: Label[];
}

/** A4 sheet of QR labels (3 x 8). The screen toolbar is hidden when printing. */
export default function Labels({ farm, unitName, total, limit, labels }: Props) {
    const { t, locale } = useTranslation();

    return (
        <div className="min-h-screen bg-stone-100 print:bg-white">
            <Head title={t('labels.title', { farm: farm.name })} />
            <style>{'@page { size: A4; margin: 8mm; }'}</style>
            <div className="mx-auto flex max-w-[210mm] flex-wrap items-center justify-between gap-3 px-4 py-4 print:hidden">
                <div>
                    <Link href={farm.map_url} className="sf-link">
                        {t('labels.back')}
                    </Link>
                    <h1 className="text-lg font-semibold">{unitName ? t('labels.heading_unit', { name: unitName }) : t('labels.heading', { farm: farm.name })}</h1>
                    <p className="text-sm text-stone-600">{t('labels.count', { count: formatNumber(labels.length, locale) })}</p>
                    {total > limit && <p className="text-sm text-amber-700">{t('labels.limited', { limit: formatNumber(limit, locale), total: formatNumber(total, locale) })}</p>}
                </div>
                <button type="button" onClick={() => window.print()} disabled={labels.length === 0} className="rounded-md bg-green-700 sf-tap px-4 py-2 text-sm font-medium text-white hover:bg-green-800 disabled:opacity-50">
                    {t('labels.print')}
                </button>
            </div>

            {labels.length === 0 ? (
                <p className="mx-auto max-w-[210mm] px-4 text-stone-600">{t('labels.empty')}</p>
            ) : (
                <div className="mx-auto grid max-w-[210mm] grid-cols-2 gap-[2mm] sm:grid-cols-3 print:grid-cols-3 bg-white p-[4mm] print:p-0">
                    {labels.map((label) => (
                        <div key={label.id} className="flex h-[34mm] items-center gap-[2mm] overflow-hidden rounded border border-stone-300 p-[2mm]" style={{ breakInside: 'avoid' }}>
                            <div className="h-[30mm] w-[30mm] shrink-0 [&_svg]:h-full [&_svg]:w-full" dangerouslySetInnerHTML={{ __html: label.svg }} />
                            <div className="min-w-0 text-[9pt] leading-tight">
                                <p className="font-mono text-[10pt] font-bold" dir="ltr">
                                    {label.tag_code}
                                </p>
                                <p className="mt-1 line-clamp-2">{label.unit || farm.name}</p>
                                {(label.row_no !== null || label.position_no !== null) && (
                                    <p className="mt-1 text-stone-600">
                                        {t('labels.row_position', {
                                            row: label.row_no === null ? '-' : formatNumber(label.row_no, locale),
                                            position: label.position_no === null ? '-' : formatNumber(label.position_no, locale),
                                        })}
                                    </p>
                                )}
                            </div>
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}

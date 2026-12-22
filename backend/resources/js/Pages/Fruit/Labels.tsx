import { Head, Link } from '@inertiajs/react';
import { formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';

interface Props {
    farm: { id: string; name: string; map_url: string; fruit_url: string };
    labels: { id: string; tag_code: string; plant: string | null; position: string | null; svg: string }[];
}

/** A4 sheet of QR labels for sample fruits (4 x 10, small enough to hang on a fruit). */
export default function FruitLabels({ farm, labels }: Props) {
    const { t, locale } = useTranslation();

    return (
        <div className="min-h-screen bg-stone-100 print:bg-white">
            <Head title={t('fruit.labels_title', { farm: farm.name })} />
            <style>{'@page { size: A4; margin: 8mm; }'}</style>
            <div className="mx-auto flex max-w-[210mm] flex-wrap items-center justify-between gap-3 px-4 py-4 print:hidden">
                <div>
                    <Link href={farm.fruit_url} className="sf-link">
                        {t('fruit.back_to_fruit')}
                    </Link>
                    <h1 className="text-lg font-semibold">{t('fruit.labels_title', { farm: farm.name })}</h1>
                    <p className="text-sm text-stone-600">{t('labels.count', { count: formatNumber(labels.length, locale) })}</p>
                </div>
                <button type="button" onClick={() => window.print()} disabled={labels.length === 0} className="rounded-md bg-green-700 sf-tap px-4 py-2 text-sm font-medium text-white hover:bg-green-800 disabled:opacity-50">
                    {t('labels.print')}
                </button>
            </div>
            {labels.length === 0 ? (
                <p className="mx-auto max-w-[210mm] px-4 text-stone-600">{t('labels.empty')}</p>
            ) : (
                <div className="mx-auto grid max-w-[210mm] grid-cols-2 gap-[2mm] sm:grid-cols-4 print:grid-cols-4 bg-white p-[4mm] print:p-0">
                    {labels.map((label) => (
                        <div key={label.id} className="flex h-[26mm] items-center gap-[1.5mm] overflow-hidden rounded border border-stone-300 p-[1.5mm]" style={{ breakInside: 'avoid' }}>
                            <div className="h-[22mm] w-[22mm] shrink-0 [&_svg]:h-full [&_svg]:w-full" dangerouslySetInnerHTML={{ __html: label.svg }} />
                            <div className="min-w-0 text-[7pt] leading-tight">
                                <p className="font-mono text-[8pt] font-bold" dir="ltr">
                                    {label.tag_code}
                                </p>
                                {label.plant && (
                                    <p className="mt-0.5 font-mono" dir="ltr">
                                        {label.plant}
                                    </p>
                                )}
                                {label.position && <p className="mt-0.5 line-clamp-2">{label.position}</p>}
                            </div>
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}

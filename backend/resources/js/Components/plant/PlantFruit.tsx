import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { formatDate, formatNumber } from '../../lib/format';
import { HttpError, http } from '../../lib/http';
import { useTranslation } from '../../lib/i18n';
import FruitCountDialog from '../map/FruitCountDialog';
import { Alert, Button, TextField } from '../ui';

export interface FruitRow {
    id: string;
    tag_code: string;
    plant: { tag_code: string; url: string } | null;
    position: string | null;
    set_on: string | null;
    status: string;
    status_label: string;
    status_on: string | null;
    notes: string | null;
    url: string;
    last: { measured_on: string; diameter_mm: number | null; weight_g: number | null; brix: number | null; colour: string | null } | null;
    measurements: number | null;
}

export interface PlantFruitData {
    countable: boolean;
    counts: { id: string; counted_on: string; stage: string; method: string; count: number; stem?: string | null }[];
    /** Banana mats: stems a count can be for. */
    stems?: { value: string; label: string }[];
    fruits: FruitRow[];
    urls: { count: string; tag: string; labels: string };
}

/** Last measurement of a sample fruit in one line. */
export function lastReading(row: FruitRow, t: (key: string, r?: Record<string, string | number>) => string, locale: string): string {
    if (!row.last) return t('fruit.not_measured');
    const parts = [
        row.last.diameter_mm !== null ? t('fruit.mm', { value: formatNumber(row.last.diameter_mm, locale, 1) }) : null,
        row.last.weight_g !== null ? t('fruit.g', { value: formatNumber(row.last.weight_g, locale, 1) }) : null,
        row.last.brix !== null ? t('fruit.brix_value', { value: formatNumber(row.last.brix, locale, 1) }) : null,
        row.last.colour,
    ].filter(Boolean);
    return `${parts.join(' · ')} (${formatDate(row.last.measured_on, locale)})`;
}

/** Fruit on the plant card: its counts and the sample fruits tagged on it. */
export default function PlantFruit({ plantId, tag, data, canRecord }: { plantId: string; tag: string; data: PlantFruitData; canRecord: boolean }) {
    const { t, locale } = useTranslation();
    const [counting, setCounting] = useState(false);
    const [tagging, setTagging] = useState(false);
    const [howMany, setHowMany] = useState('1');
    const [position, setPosition] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<string | null>(null);
    const [labelsUrl, setLabelsUrl] = useState<string | null>(null);

    if (!data.countable) {
        return (
            <section className="mt-6 rounded-lg border border-stone-200 p-3 text-sm text-stone-600" aria-label={t('fruit.section')}>
                {t('fruit.leaf_crop')}
            </section>
        );
    }

    const tagFruits = async () => {
        setErrors({});
        try {
            const result = await http.post<{ fruits: { id: string }[]; labels_url: string }>(data.urls.tag, { count: Number(howMany) || 1, position: position.trim() || null });
            setTagging(false);
            setLabelsUrl(result.labels_url);
            setNotice(t('fruit.tagged', { count: formatNumber(result.fruits.length, locale) }));
            router.reload({ only: ['fruit'] });
        } catch (error) {
            if (error instanceof HttpError && error.status === 422) setErrors(error.fieldErrors());
        }
    };

    return (
        <section className="mt-6" aria-labelledby="plant-fruit">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 id="plant-fruit" className="text-lg font-semibold">
                    {t('fruit.section')}
                </h2>
                {canRecord && (
                    <div className="flex gap-1.5">
                        <Button onClick={() => setCounting(true)}>{t('fruit.count_button')}</Button>
                        <Button onClick={() => setTagging(!tagging)}>{t('fruit.tag_button')}</Button>
                    </div>
                )}
            </div>
            {notice && (
                <Alert tone="success">
                    {notice}{' '}
                    {labelsUrl && (
                        <a href={labelsUrl} className="font-medium underline">
                            {t('fruit.print_labels')}
                        </a>
                    )}
                </Alert>
            )}
            {tagging && (
                <div className="mt-2 grid items-end gap-2 rounded-md border border-stone-200 p-3 sm:grid-cols-[8rem_1fr_auto]">
                    <TextField label={t('fruit.how_many')} type="number" min={1} max={50} value={howMany} onChange={(e) => setHowMany(e.target.value)} error={errors.count} />
                    <TextField label={t('fruit.position')} hint={t('fruit.position_hint')} value={position} onChange={(e) => setPosition(e.target.value)} error={errors.position ?? errors.plant} />
                    <Button variant="primary" onClick={tagFruits}>
                        {t('fruit.tag_save')}
                    </Button>
                </div>
            )}

            <h3 className="mt-3 text-sm font-medium text-stone-700">{t('fruit.counts')}</h3>
            {data.counts.length === 0 ? (
                <p className="text-sm text-stone-500">{t('fruit.no_counts')}</p>
            ) : (
                <ul className="mt-1 divide-y divide-stone-100 text-sm">
                    {data.counts.map((c) => (
                        <li key={c.id} className="flex justify-between gap-2 py-1">
                            <span>
                                {formatDate(c.counted_on, locale)} · {c.stage}
                                {c.stem && <span className="text-stone-500"> · {c.stem}</span>}
                            </span>
                            <span className="font-medium">
                                {formatNumber(c.count, locale)} <span className="font-normal text-stone-500">({c.method})</span>
                            </span>
                        </li>
                    ))}
                </ul>
            )}

            <div className="mt-3 flex items-center justify-between">
                <h3 className="text-sm font-medium text-stone-700">{t('fruit.samples_on_plant')}</h3>
                {data.fruits.length > 0 && (
                    <a href={data.urls.labels} className="text-xs font-medium text-green-700 hover:underline">
                        {t('fruit.print_labels')}
                    </a>
                )}
            </div>
            {data.fruits.length === 0 ? (
                <p className="text-sm text-stone-500">{t('fruit.no_samples')}</p>
            ) : (
                <ul className="mt-1 divide-y divide-stone-100 text-sm">
                    {data.fruits.map((f) => (
                        <li key={f.id} className="flex flex-wrap justify-between gap-2 py-1.5">
                            <Link href={f.url} className="font-mono text-green-800 hover:underline" dir="ltr">
                                {f.tag_code}
                            </Link>
                            <span className="text-stone-600">
                                {f.status_label} · {lastReading(f, t, locale)}
                            </span>
                        </li>
                    ))}
                </ul>
            )}

            {counting && (
                <FruitCountDialog
                    source={{ plantId, tag, url: data.urls.count, stems: data.stems }}
                    onClose={() => setCounting(false)}
                    onSaved={(estimate) => {
                        setCounting(false);
                        setNotice(t('fruit.saved', { estimate: formatNumber(estimate, locale) }));
                        router.reload({ only: ['fruit', 'timeline'] });
                    }}
                />
            )}
        </section>
    );
}

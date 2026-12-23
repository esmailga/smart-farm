import { useEffect, useMemo, useState } from 'react';
import { formatNumber } from '../../lib/format';
import { HttpError, http } from '../../lib/http';
import { useTranslation } from '../../lib/i18n';
import { useToday } from '../../lib/today';
import { Alert, Button, Modal, SelectField, TextArea, TextField } from '../ui';

export const FRUIT_STAGES = ['flower', 'fruit_set', 'young', 'mature', 'ripe'] as const;

interface SamplePlant {
    id: string;
    tag_code: string;
    row_no: number | null;
    position_no: number | null;
}

interface Props {
    /** One plant, or an area counted on sample plants (or estimated as a whole). */
    source: { plantId: string; tag: string; url: string; stems?: { value: string; label: string }[] } | { landUnitId: string; name: string; url: string; samplesUrl: string };
    onClose: () => void;
    onSaved: (estimate: number) => void;
}


/**
 * Records a fruit count. For one plant: the count. For an area: counts on a spread of
 * sample plants (averaged and multiplied by the area's plants), or a quick total estimate.
 */
export default function FruitCountDialog({ source, onClose, onSaved }: Props) {
    const { t, locale } = useTranslation();
    const today = useToday();
    const isArea = 'landUnitId' in source;
    const [stage, setStage] = useState<string>('fruit_set');
    const [method, setMethod] = useState<string>(isArea ? 'sampled' : 'full');
    const [date, setDate] = useState(today());
    const [count, setCount] = useState('');
    const [estimate, setEstimate] = useState('');
    const [notes, setNotes] = useState('');
    const stems = !isArea ? (source.stems ?? []) : [];
    const [stemId, setStemId] = useState('');
    const [sampleSize, setSampleSize] = useState(10);
    const [plants, setPlants] = useState<SamplePlant[]>([]);
    const [total, setTotal] = useState(0);
    const [counts, setCounts] = useState<Record<string, string>>({});
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [failed, setFailed] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        if (!isArea) return;
        http.get<{ total: number; plants: SamplePlant[] }>(`${source.samplesUrl}?size=${sampleSize}`)
            .then((result) => {
                setPlants(result.plants);
                setTotal(result.total);
            })
            .catch(() => setFailed(t('common.error')));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [isArea, sampleSize]);

    const filled = plants.filter((p) => counts[p.id] !== undefined && counts[p.id] !== '');
    const preview = useMemo(() => {
        if (!isArea || method !== 'sampled' || filled.length === 0) return null;
        const sum = filled.reduce((acc, p) => acc + Number(counts[p.id] || 0), 0);
        return Math.round((sum / filled.length) * Math.max(total, filled.length));
    }, [isArea, method, filled, counts, total]);

    const save = async () => {
        setBusy(true);
        setErrors({});
        setFailed(null);
        try {
            const body = isArea
                ? {
                      land_unit_id: source.landUnitId,
                      stage,
                      method,
                      counted_on: date,
                      samples: filled.map((p) => ({ plant_id: p.id, count: Number(counts[p.id]) })),
                      estimated_total: method === 'estimated' && estimate !== '' ? Number(estimate) : null,
                      notes: notes.trim() || null,
                  }
                : { stage, method, counted_on: date, count: count === '' ? null : Number(count), notes: notes.trim() || null, plant_stem_id: stemId || null };
            const result = await http.post<{ count: { estimated_total: number } }>(source.url, body);
            onSaved(result.count.estimated_total);
        } catch (error) {
            if (error instanceof HttpError && error.status === 422) setErrors(error.fieldErrors());
            else setFailed(t('common.error'));
        } finally {
            setBusy(false);
        }
    };

    const general = errors.samples ?? errors.crop_id ?? errors.count ?? errors.land_unit_id;

    return (
        <Modal
            open
            wide={isArea}
            onClose={onClose}
            title={t('fruit.count_title')}
            footer={
                <>
                    <Button onClick={onClose}>{t('common.cancel')}</Button>
                    <Button variant="primary" onClick={save} disabled={busy}>
                        {busy ? t('common.saving') : t('fruit.save_count')}
                    </Button>
                </>
            }
        >
            <p className="text-sm text-stone-600">{isArea ? t('fruit.count_area', { name: source.name }) : t('fruit.count_plant', { tag: source.tag })}</p>
            {failed && <Alert>{failed}</Alert>}
            {general && <Alert>{general}</Alert>}
            <div className="grid gap-3 sm:grid-cols-3">
                <SelectField label={t('fruit.stage')} value={stage} onChange={(e) => setStage(e.target.value)} error={errors.stage}>
                    {FRUIT_STAGES.map((s) => (
                        <option key={s} value={s}>
                            {t(`fruit.stages.${s}`)}
                        </option>
                    ))}
                </SelectField>
                <SelectField label={t('fruit.method')} value={method} onChange={(e) => setMethod(e.target.value)} error={errors.method}>
                    {(isArea ? ['sampled', 'estimated'] : ['full', 'estimated']).map((m) => (
                        <option key={m} value={m}>
                            {t(`fruit.methods.${m}`)}
                        </option>
                    ))}
                </SelectField>
                <TextField label={t('fruit.counted_on')} type="date" max={today()} value={date} onChange={(e) => setDate(e.target.value)} error={errors.counted_on} />
            </div>

            {stems.length > 0 && (
                <SelectField label={t('stems.count_stem')} hint={t('stems.count_stem_hint')} value={stemId} onChange={(e) => setStemId(e.target.value)} error={errors.plant_stem_id}>
                    <option value="">{t('stems.whole_mat')}</option>
                    {stems.map((stem) => (
                        <option key={stem.value} value={stem.value}>
                            {stem.label}
                        </option>
                    ))}
                </SelectField>
            )}
            {!isArea && <TextField label={t('fruit.count')} type="number" min={0} step={1} inputMode="numeric" value={count} onChange={(e) => setCount(e.target.value)} error={errors.count} />}

            {isArea && method === 'estimated' && (
                <TextField label={t('fruit.estimated_total')} hint={t('fruit.estimated_hint')} type="number" min={0} step={1} inputMode="numeric" value={estimate} onChange={(e) => setEstimate(e.target.value)} error={errors.estimated_total} />
            )}

            {isArea && method === 'sampled' && (
                <fieldset className="space-y-2">
                    <legend className="text-sm font-medium text-stone-700">{t('fruit.samples')}</legend>
                    <p className="text-xs text-stone-500">{t('fruit.samples_hint', { total: formatNumber(total, locale) })}</p>
                    <SelectField label={t('fruit.sample_size')} value={String(sampleSize)} onChange={(e) => setSampleSize(Number(e.target.value))}>
                        {[5, 10, 20, 30, 50].map((n) => (
                            <option key={n} value={n}>
                                {formatNumber(n, locale)}
                            </option>
                        ))}
                    </SelectField>
                    <div className="grid max-h-72 gap-2 overflow-y-auto sm:grid-cols-2">
                        {plants.map((p) => (
                            <TextField
                                key={p.id}
                                label={`${p.tag_code}${p.row_no !== null ? ` · ${t('labels.row_position', { row: formatNumber(p.row_no, locale), position: p.position_no === null ? '-' : formatNumber(p.position_no, locale) })}` : ''}`}
                                type="number"
                                min={0}
                                step={1}
                                inputMode="numeric"
                                value={counts[p.id] ?? ''}
                                onChange={(e) => setCounts({ ...counts, [p.id]: e.target.value })}
                            />
                        ))}
                    </div>
                    {preview !== null && (
                        <p className="rounded-md bg-green-50 p-2 text-sm text-green-900">
                            {t('fruit.preview', { plants: formatNumber(filled.length, locale), estimate: formatNumber(preview, locale), total: formatNumber(total, locale) })}
                        </p>
                    )}
                </fieldset>
            )}
            <TextArea label={t('plant.notes')} value={notes} onChange={(e) => setNotes(e.target.value)} error={errors.notes} maxLength={2000} />
        </Modal>
    );
}

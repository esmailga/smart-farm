import { useState } from 'react';
import { HttpError, http } from '../../lib/http';
import { useTranslation } from '../../lib/i18n';
import { useToday } from '../../lib/today';
import type { CropOption, CropSelection } from '../../types/farm';
import CropFields from '../CropFields';
import { Alert, Button, Modal, SelectField, TextArea, TextField } from '../ui';

interface Option {
    value: string;
    label: string;
}

export interface PlanFormOptions {
    areas: Option[];
    crops: CropOption[];
    crew: Option[];
}

interface Props {
    url: string;
    options: PlanFormOptions;
    onClose: () => void;
    onSaved: () => void;
}


/**
 * Plans a harvest (or a qat cut) for an area. Leave the expected yield empty to work it
 * out from the latest fruit count and the sample fruits' weight. A repeat interval
 * plans the next cut when this one is logged. Chosen workers get a harvest task.
 */
export default function HarvestPlanForm({ url, options, onClose, onSaved }: Props) {
    const { t } = useTranslation();
    const today = useToday();
    const [areaId, setAreaId] = useState(options.areas[0]?.value ?? '');
    const [crop, setCrop] = useState<CropSelection>({ crop_id: null, crop_variety_id: null, rootstock_id: null });
    const [date, setDate] = useState(today());
    const [expected, setExpected] = useState('');
    const [avgWeight, setAvgWeight] = useState('');
    const [repeat, setRepeat] = useState('');
    const [notes, setNotes] = useState('');
    const [crew, setCrew] = useState<string[]>([]);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const leaf = crop.crop_id ? options.crops.find((c) => c.id === crop.crop_id)?.harvest_part === 'leaf' : false;

    const save = async () => {
        setBusy(true);
        setErrors({});
        try {
            await http.post(url, {
                land_unit_id: areaId,
                crop_id: crop.crop_id,
                crop_variety_id: crop.crop_variety_id,
                planned_on: date,
                expected_kg: expected === '' ? null : Number(expected),
                avg_fruit_g: avgWeight === '' || leaf ? null : Number(avgWeight),
                repeat_every_days: repeat === '' ? null : Number(repeat),
                notes: notes.trim() || null,
                crew,
            });
            onSaved();
        } catch (error) {
            if (error instanceof HttpError && error.status === 422) setErrors(error.fieldErrors());
        } finally {
            setBusy(false);
        }
    };

    return (
        <Modal
            open
            wide
            onClose={onClose}
            title={t('plan.add')}
            footer={
                <>
                    <Button onClick={onClose}>{t('common.cancel')}</Button>
                    <Button variant="primary" onClick={save} disabled={busy || !areaId}>
                        {busy ? t('common.saving') : t('plan.save')}
                    </Button>
                </>
            }
        >
            {errors.plan && <Alert>{errors.plan}</Alert>}
            <div className="grid gap-3 sm:grid-cols-2">
                <SelectField label={t('plan.area')} value={areaId} onChange={(e) => setAreaId(e.target.value)} error={errors.land_unit_id}>
                    {options.areas.map((a) => (
                        <option key={a.value} value={a.value}>
                            {a.label}
                        </option>
                    ))}
                </SelectField>
                <TextField label={t('plan.date')} type="date" value={date} onChange={(e) => setDate(e.target.value)} error={errors.planned_on} />
            </div>
            <CropFields crops={options.crops} value={crop} onChange={setCrop} errors={errors} allowNone hideRootstock />
            <p className="text-xs text-stone-500">{t('plan.crop_hint')}</p>
            <div className="grid gap-3 sm:grid-cols-3">
                <TextField label={t('plan.expected_kg')} hint={leaf ? undefined : t('plan.expected_hint')} type="number" min={0} step="any" inputMode="decimal" value={expected} onChange={(e) => setExpected(e.target.value)} error={errors.expected_kg} />
                {!leaf && <TextField label={t('plan.avg_fruit_g')} hint={t('plan.avg_hint')} type="number" min={0} step="any" inputMode="decimal" value={avgWeight} onChange={(e) => setAvgWeight(e.target.value)} error={errors.avg_fruit_g} />}
                <TextField label={t('plan.repeat_days')} hint={leaf ? t('plan.repeat_hint_qat') : t('plan.repeat_hint')} type="number" min={7} max={365} step={1} value={repeat} onChange={(e) => setRepeat(e.target.value)} error={errors.repeat_every_days} />
            </div>
            {options.crew.length > 0 && (
                <fieldset>
                    <legend className="text-sm font-medium text-stone-700">{t('plan.crew')}</legend>
                    <p className="text-xs text-stone-500">{t('plan.crew_hint')}</p>
                    <div className="mt-1 grid gap-1 sm:grid-cols-2">
                        {options.crew.map((w) => (
                            <label key={w.value} className="flex items-center gap-2 text-sm">
                                <input type="checkbox" checked={crew.includes(w.value)} onChange={(e) => setCrew(e.target.checked ? [...crew, w.value] : crew.filter((id) => id !== w.value))} />
                                <bdi>{w.label}</bdi>
                            </label>
                        ))}
                    </div>
                </fieldset>
            )}
            <TextArea label={t('plant.notes')} value={notes} onChange={(e) => setNotes(e.target.value)} error={errors.notes} maxLength={2000} />
        </Modal>
    );
}

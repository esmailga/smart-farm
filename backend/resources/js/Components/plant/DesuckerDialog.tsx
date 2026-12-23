import { useState } from 'react';
import { formatNumber } from '../../lib/format';
import { HttpError, http } from '../../lib/http';
import { useTranslation } from '../../lib/i18n';
import { useToday } from '../../lib/today';
import type { Option } from '../../types/farm';
import { Alert, Button, Modal, SelectField, TextArea, TextField } from '../ui';

interface Props {
    url: string;
    plantIds: string[];
    /** Banana mats among the plants; only they are recorded. */
    mats: number;
    /** Managers may set the next round as a repeating task. */
    canPlanNext: boolean;
    workers: Option[];
    units: { id: string; name: string }[];
    landUnitId: string | null;
    onClose: () => void;
    onSaved: (recorded: number, nextDue: string | null) => void;
}


/** Records a desuckering round (unwanted suckers cut out) on one mat or many, with an optional next round. */
export default function DesuckerDialog({ url, plantIds, mats, canPlanNext, workers, units, landUnitId, onClose, onSaved }: Props) {
    const { t, locale } = useTranslation();
    const today = useToday();
    const [date, setDate] = useState(today());
    const [removed, setRemoved] = useState('');
    const [notes, setNotes] = useState('');
    const [planNext, setPlanNext] = useState(false);
    const [nextDays, setNextDays] = useState('45');
    const [unitId, setUnitId] = useState(landUnitId ?? '');
    const [assignees, setAssignees] = useState<string[]>([]);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [failed, setFailed] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    const save = async () => {
        setBusy(true);
        setErrors({});
        setFailed(null);
        try {
            const result = await http.post<{ recorded: number; task: { due_on: string | null } | null }>(url, {
                plant_ids: plantIds,
                done_on: date,
                removed_count: removed === '' ? null : Number(removed),
                notes: notes.trim() || null,
                ...(planNext ? { next_in_days: Number(nextDays), land_unit_id: unitId || null, assignees } : {}),
            });
            onSaved(result.recorded, result.task?.due_on ?? null);
        } catch (error) {
            if (error instanceof HttpError && error.status === 422) setErrors(error.fieldErrors());
            else setFailed(t('common.error'));
        } finally {
            setBusy(false);
        }
    };

    const toggle = (id: string) => setAssignees(assignees.includes(id) ? assignees.filter((a) => a !== id) : [...assignees, id]);

    return (
        <Modal
            open
            onClose={onClose}
            title={t('stems.desucker_title')}
            footer={
                <>
                    <Button onClick={onClose}>{t('common.cancel')}</Button>
                    <Button variant="primary" onClick={save} disabled={busy || mats === 0}>
                        {busy ? t('common.saving') : t('common.save')}
                    </Button>
                </>
            }
        >
            <p className="text-sm text-stone-600">{t('stems.desucker_mats', { count: formatNumber(mats, locale) })}</p>
            <p className="text-xs text-stone-500">{t('stems.desucker_hint')}</p>
            {failed && <Alert>{failed}</Alert>}
            {errors.plant_ids && <Alert>{errors.plant_ids}</Alert>}
            <div className="grid grid-cols-2 gap-3">
                <TextField label={t('stems.date')} type="date" max={today()} value={date} onChange={(e) => setDate(e.target.value)} error={errors.done_on} />
                <TextField
                    label={mats > 1 ? t('stems.removed_count_each') : t('stems.removed_count')}
                    type="number"
                    min={0}
                    max={100}
                    value={removed}
                    onChange={(e) => setRemoved(e.target.value)}
                    error={errors.removed_count}
                />
            </div>
            <TextArea label={t('plant.notes')} value={notes} onChange={(e) => setNotes(e.target.value)} error={errors.notes} maxLength={2000} rows={2} />
            {canPlanNext && (
                <div className="space-y-3 rounded-md border border-stone-200 p-3">
                    <label className="flex items-center gap-2 text-sm font-medium">
                        <input type="checkbox" checked={planNext} onChange={(e) => setPlanNext(e.target.checked)} />
                        {t('stems.plan_next')}
                    </label>
                    {planNext && (
                        <>
                            <div className="grid grid-cols-2 gap-3">
                                <TextField label={t('stems.next_in_days')} hint={t('stems.next_in_days_hint')} type="number" min={7} max={180} value={nextDays} onChange={(e) => setNextDays(e.target.value)} error={errors.next_in_days} />
                                <SelectField label={t('tasks.section')} value={unitId} onChange={(e) => setUnitId(e.target.value)} error={errors.land_unit_id}>
                                    <option value="">{t('tasks.whole_farm')}</option>
                                    {units.map((unit) => (
                                        <option key={unit.id} value={unit.id}>
                                            {unit.name}
                                        </option>
                                    ))}
                                </SelectField>
                            </div>
                            {workers.length > 0 && (
                                <fieldset>
                                    <legend className="mb-1 text-sm font-medium text-stone-700">{t('tasks.workers')}</legend>
                                    <div className="grid grid-cols-2 gap-1">
                                        {workers.map((worker) => (
                                            <label key={worker.value} className="flex items-center gap-2 text-sm">
                                                <input type="checkbox" checked={assignees.includes(worker.value)} onChange={() => toggle(worker.value)} />
                                                {worker.label}
                                            </label>
                                        ))}
                                    </div>
                                </fieldset>
                            )}
                        </>
                    )}
                </div>
            )}
        </Modal>
    );
}

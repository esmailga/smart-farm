import { useState } from 'react';
import { HttpError, http } from '../../lib/http';
import { useTranslation } from '../../lib/i18n';
import type { LandUnit, MapTask, Option } from '../../types/farm';
import { Alert, Button, Modal, SelectField, TextArea, TextField } from '../ui';

interface Props {
    url: string;
    units: LandUnit[];
    landUnitId: string | null;
    /** Workers to choose from; empty for a worker creating their own task. */
    workers: Option[];
    onClose: () => void;
    onSaved: (tasks: MapTask[]) => void;
}

/** A new task: managers assign workers; workers create one for themselves. */
export default function TaskForm({ url, units, landUnitId, workers, onClose, onSaved }: Props) {
    const { t } = useTranslation();
    const [title, setTitle] = useState('');
    const [description, setDescription] = useState('');
    const [unitId, setUnitId] = useState(landUnitId ?? '');
    const [dueOn, setDueOn] = useState('');
    const [assignees, setAssignees] = useState<string[]>([]);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [failed, setFailed] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    const toggle = (id: string) => setAssignees(assignees.includes(id) ? assignees.filter((a) => a !== id) : [...assignees, id]);

    const save = async () => {
        setBusy(true);
        setErrors({});
        setFailed(null);
        try {
            const result = await http.post<{ tasks: MapTask[] }>(url, {
                title: title.trim(),
                description: description.trim() || null,
                land_unit_id: unitId || null,
                due_on: dueOn || null,
                assignees,
            });
            onSaved(result.tasks);
        } catch (error) {
            if (error instanceof HttpError && error.status === 422) setErrors(error.fieldErrors());
            else setFailed(t('common.error'));
        } finally {
            setBusy(false);
        }
    };

    const assigneeError = Object.entries(errors).find(([key]) => key.startsWith('assignees'))?.[1];

    return (
        <Modal
            open
            onClose={onClose}
            title={t('tasks.new')}
            footer={
                <>
                    <Button onClick={onClose}>{t('common.cancel')}</Button>
                    <Button variant="primary" onClick={save} disabled={busy || title.trim() === ''}>
                        {busy ? t('common.saving') : t('common.save')}
                    </Button>
                </>
            }
        >
            {failed && <Alert>{failed}</Alert>}
            <TextField label={t('tasks.task_title')} value={title} onChange={(e) => setTitle(e.target.value)} error={errors.title} maxLength={255} autoFocus />
            <TextArea label={t('tasks.description')} value={description} onChange={(e) => setDescription(e.target.value)} error={errors.description} rows={3} />
            <div className="grid grid-cols-2 gap-3">
                <SelectField label={t('tasks.section')} value={unitId} onChange={(e) => setUnitId(e.target.value)} error={errors.land_unit_id}>
                    <option value="">{t('tasks.whole_farm')}</option>
                    {units.map((unit) => (
                        <option key={unit.id} value={unit.id}>
                            {unit.name}
                        </option>
                    ))}
                </SelectField>
                <TextField label={t('tasks.due')} type="date" value={dueOn} onChange={(e) => setDueOn(e.target.value)} error={errors.due_on} />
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
                    {assigneeError && <p className="mt-1 text-xs text-red-700">{assigneeError}</p>}
                </fieldset>
            )}
        </Modal>
    );
}

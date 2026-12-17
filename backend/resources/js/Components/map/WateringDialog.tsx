import { useMemo, useState } from 'react';
import { HttpError, http } from '../../lib/http';
import { useTranslation } from '../../lib/i18n';
import type { IrrigationOptions, LandUnit } from '../../types/farm';
import { Alert, Button, Modal, SelectField, TextArea, TextField } from '../ui';

interface Props {
    /** The area the dialog was opened from, if any. */
    landUnitId: string | null;
    units: LandUnit[];
    options: IrrigationOptions;
    url: string;
    onClose: () => void;
    onSaved: (wateringId: string) => void;
}

const today = () => new Date().toISOString().slice(0, 10);

/**
 * Records a watering: an area (or the whole farm), optionally from an irrigation plan line
 * (its method, source and hours are filled in), with how long or how much was given.
 */
export default function WateringDialog({ landUnitId, units, options, url, onClose, onSaved }: Props) {
    const { t } = useTranslation();
    const lines = useMemo(
        () =>
            options.plans
                .flatMap((plan) => plan.lines.map((line) => ({ ...line, plan })))
                // Plans for the opened area first, then today's lines.
                .sort((a, b) => Number(b.plan.land_unit_id === landUnitId) - Number(a.plan.land_unit_id === landUnitId) || Number(b.due_now) - Number(a.due_now)),
        [options.plans, landUnitId],
    );
    const first = lines.find((l) => l.due_now && (l.plan.land_unit_id === null || l.plan.land_unit_id === landUnitId)) ?? null;

    const [lineId, setLineId] = useState(first?.id ?? '');
    const [unitId, setUnitId] = useState(landUnitId ?? first?.plan.land_unit_id ?? '');
    const [method, setMethod] = useState(first?.method ?? options.methods[0]?.value ?? '');
    const [sourceId, setSourceId] = useState(first?.irrigation_asset_id ?? '');
    const [date, setDate] = useState(today());
    const [hours, setHours] = useState(first?.hours != null ? String(first.hours) : '');
    const [litres, setLitres] = useState('');
    const [notes, setNotes] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [failed, setFailed] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    const chooseLine = (id: string) => {
        setLineId(id);
        const line = lines.find((l) => l.id === id);
        if (!line) return;
        setMethod(line.method);
        setSourceId(line.irrigation_asset_id ?? '');
        if (line.hours != null) setHours(String(line.hours));
        if (line.plan.land_unit_id && !landUnitId) setUnitId(line.plan.land_unit_id);
    };

    const save = async () => {
        setBusy(true);
        setErrors({});
        setFailed(null);
        try {
            const response = await http.post<{ watering: { id: string } }>(url, {
                irrigation_plan_line_id: lineId || null,
                land_unit_id: unitId || null,
                method,
                irrigation_asset_id: sourceId || null,
                watered_on: date,
                hours: hours === '' ? null : Number(hours),
                litres: litres === '' ? null : Number(litres),
                notes: notes.trim() || null,
            });
            onSaved(response.watering.id);
        } catch (error) {
            if (error instanceof HttpError && error.status === 422) setErrors(error.fieldErrors());
            else setFailed(t('common.error'));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Modal
            open
            onClose={onClose}
            title={t('irrigation.title')}
            footer={
                <>
                    <Button onClick={onClose}>{t('common.cancel')}</Button>
                    <Button variant="primary" onClick={save} disabled={busy}>
                        {busy ? t('common.saving') : t('common.save')}
                    </Button>
                </>
            }
        >
            {failed && <Alert>{failed}</Alert>}
            {errors.irrigation_plan_line_id && <Alert>{errors.irrigation_plan_line_id}</Alert>}
            <SelectField label={t('irrigation.plan_line')} value={lineId} onChange={(e) => chooseLine(e.target.value)}>
                <option value="">{t('irrigation.no_plan')}</option>
                {lines.map((line) => (
                    <option key={line.id} value={line.id}>
                        {[line.plan.name, line.stage, line.summary].filter(Boolean).join(' · ')}
                        {line.due_now ? ` (${t('irrigation.due_now')})` : ''}
                    </option>
                ))}
            </SelectField>
            <div className="grid gap-3 sm:grid-cols-2">
                <SelectField label={t('irrigation.area')} value={unitId} onChange={(e) => setUnitId(e.target.value)} error={errors.land_unit_id}>
                    <option value="">{t('irrigation.whole_farm')}</option>
                    {units.map((u) => (
                        <option key={u.id} value={u.id}>
                            {u.name}
                        </option>
                    ))}
                </SelectField>
                <TextField label={t('irrigation.date')} type="date" max={today()} value={date} onChange={(e) => setDate(e.target.value)} error={errors.watered_on} />
                <SelectField label={t('irrigation.method')} value={method} onChange={(e) => setMethod(e.target.value)} error={errors.method}>
                    {options.methods.map((m) => (
                        <option key={m.value} value={m.value}>
                            {m.label}
                        </option>
                    ))}
                </SelectField>
                <SelectField label={t('irrigation.source')} value={sourceId} onChange={(e) => setSourceId(e.target.value)} error={errors.irrigation_asset_id}>
                    <option value="">{t('irrigation.no_source')}</option>
                    {options.sources.map((s) => (
                        <option key={s.value} value={s.value}>
                            {s.label}
                        </option>
                    ))}
                </SelectField>
                <TextField label={t('irrigation.hours')} type="number" min={0} step="any" inputMode="decimal" value={hours} onChange={(e) => setHours(e.target.value)} error={errors.hours} />
                <TextField label={t('irrigation.litres')} type="number" min={0} step="any" inputMode="decimal" value={litres} onChange={(e) => setLitres(e.target.value)} error={errors.litres} />
            </div>
            <TextArea label={t('irrigation.notes')} value={notes} onChange={(e) => setNotes(e.target.value)} error={errors.notes} maxLength={2000} />
        </Modal>
    );
}

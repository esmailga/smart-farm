import { useMemo, useState } from 'react';
import { HttpError, http } from '../../lib/http';
import { useTranslation } from '../../lib/i18n';
import { useToday } from '../../lib/today';
import type { IrrigationOptions, LandUnit } from '../../types/farm';
import { Alert, Button, Modal, SelectField, TextArea, TextField } from '../ui';

const WHOLE_FARM = 'farm';

interface Props {
    /** The area the dialog was opened from, if any. */
    landUnitId: string | null;
    units: LandUnit[];
    options: IrrigationOptions;
    url: string;
    onClose: () => void;
    onSaved: (wateringId: string) => void;
}


/**
 * Records a watering: an area (or the whole farm), optionally from an irrigation plan line
 * (its area, method, source and hours are filled in), with how long or how much was given.
 */
export default function WateringDialog({ landUnitId, units, options, url, onClose, onSaved }: Props) {
    const { t } = useTranslation();
    const today = useToday();
    // The opened area with the areas around and inside it.
    const related = useMemo(() => {
        const parent = new Map(units.map((u) => [u.id, u.parent_id]));
        const inside = (id: string | null, outer: string) => {
            for (let at = id; at; at = parent.get(at) ?? null) if (at === outer) return true;
            return false;
        };
        return (areaId: string | null) => landUnitId === null || areaId === null || inside(areaId, landUnitId) || inside(landUnitId, areaId);
    }, [units, landUnitId]);
    const lines = useMemo(
        () =>
            options.plans
                .flatMap((plan) => plan.lines.map((line) => ({ ...line, plan })))
                // Plans for the opened area first, then today's lines.
                .sort((a, b) => Number(related(b.plan.area_id)) - Number(related(a.plan.area_id)) || Number(b.due_now) - Number(a.due_now)),
        [options.plans, related],
    );
    const first = lines.find((l) => l.due_now && related(l.plan.area_id)) ?? null;

    const [lineId, setLineId] = useState(first?.id ?? '');
    const [unitId, setUnitId] = useState(landUnitId ?? first?.plan.area_id ?? '');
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
        if (!landUnitId) setUnitId(line.plan.area_id ?? '');
    };

    const save = async () => {
        if (unitId === '') {
            setErrors({ land_unit_id: t('watering.choose_area') });
            return;
        }
        setBusy(true);
        setErrors({});
        setFailed(null);
        try {
            const response = await http.post<{ watering: { id: string } }>(url, {
                irrigation_plan_line_id: lineId || null,
                land_unit_id: unitId === WHOLE_FARM ? null : unitId,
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
            title={t('watering.title')}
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
            <SelectField label={t('watering.plan_line')} value={lineId} onChange={(e) => chooseLine(e.target.value)}>
                <option value="">{t('watering.no_plan')}</option>
                {lines.map((line) => (
                    <option key={line.id} value={line.id}>
                        {[line.plan.name, line.stage, line.summary].filter(Boolean).join(' · ')}
                        {line.due_now ? ` (${t('watering.due_now')})` : ''}
                    </option>
                ))}
            </SelectField>
            <div className="grid gap-3 sm:grid-cols-2">
                <SelectField label={t('watering.area')} value={unitId} onChange={(e) => setUnitId(e.target.value)} error={errors.land_unit_id}>
                    {/* Never the whole farm by itself: it would count as watering every crop. */}
                    <option value="" disabled>
                        {t('watering.choose_area')}
                    </option>
                    <option value={WHOLE_FARM}>{t('watering.whole_farm')}</option>
                    {units.map((u) => (
                        <option key={u.id} value={u.id}>
                            {u.name}
                        </option>
                    ))}
                </SelectField>
                <TextField label={t('watering.date')} type="date" max={today()} value={date} onChange={(e) => setDate(e.target.value)} error={errors.watered_on} />
                <SelectField label={t('watering.method')} value={method} onChange={(e) => setMethod(e.target.value)} error={errors.method}>
                    {options.methods.map((m) => (
                        <option key={m.value} value={m.value}>
                            {m.label}
                        </option>
                    ))}
                </SelectField>
                <SelectField label={t('watering.source')} value={sourceId} onChange={(e) => setSourceId(e.target.value)} error={errors.irrigation_asset_id}>
                    <option value="">{t('watering.no_source')}</option>
                    {options.sources.map((s) => (
                        <option key={s.value} value={s.value}>
                            {s.label}
                        </option>
                    ))}
                </SelectField>
                <TextField label={t('watering.hours')} type="number" min={0} step="any" inputMode="decimal" value={hours} onChange={(e) => setHours(e.target.value)} error={errors.hours} />
                <TextField label={t('watering.litres')} type="number" min={0} step="any" inputMode="decimal" value={litres} onChange={(e) => setLitres(e.target.value)} error={errors.litres} />
            </div>
            <TextArea label={t('watering.notes')} value={notes} onChange={(e) => setNotes(e.target.value)} error={errors.notes} maxLength={2000} />
        </Modal>
    );
}

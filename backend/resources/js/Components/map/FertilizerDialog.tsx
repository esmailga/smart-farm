import { useMemo, useState } from 'react';
import { formatNumber } from '../../lib/format';
import { HttpError, http } from '../../lib/http';
import { useTranslation } from '../../lib/i18n';
import { useToday } from '../../lib/today';
import type { FertilizerOptions, LandUnit, Option } from '../../types/farm';
import { Alert, Button, Modal, SelectField, TextArea, TextField } from '../ui';

interface Props {
    /** The section the dialog was opened from, if any. */
    landUnitId: string | null;
    units: LandUnit[];
    options: FertilizerOptions;
    warehouses: (Option & { shared: boolean })[];
    url: string;
    manageUrl: string | null;
    /** A plan line to start from, e.g. when finishing a fertilizer task. */
    initialLineId?: string | null;
    /** Only the opened section's row, e.g. for a task on one section. */
    sectionOnly?: boolean;
    onClose: () => void;
    onSaved: (applicationId: string) => void;
}

interface AreaRow {
    land_unit_id: string | null;
    quantity: string;
    unit: string;
    planned: string | null;
}


/**
 * Records a fertilizer application: pick a plan line (its planned amount for each section
 * is filled in) or a fertilizer without a plan, then the amount actually used per section.
 */
export default function FertilizerDialog({ landUnitId, units, options, warehouses, url, manageUrl, initialLineId = null, sectionOnly = false, onClose, onSaved }: Props) {
    const { t, locale } = useTranslation();
    const today = useToday();
    const lines = useMemo(
        () => options.plans.flatMap((plan) => plan.lines.map((line) => ({ ...line, plan }))).sort((a, b) => Number(b.due_now) - Number(a.due_now)),
        [options.plans],
    );
    const unitsFor = (itemId: string) => {
        const item = options.items.find((i) => i.value === itemId);
        return item ? options.units[item.dimension as 'mass' | 'volume'] ?? [] : [];
    };
    const defaultUnit = (itemId: string) => options.items.find((i) => i.value === itemId)?.default_unit ?? 'kg';

    const firstLine = (initialLineId ? lines.find((l) => l.id === initialLineId) : null) ?? lines.find((l) => l.due_now) ?? null;
    const rowsFor = (lineId: string, itemId: string): AreaRow[] => {
        const line = lines.find((l) => l.id === lineId);
        if (line && line.amounts.length > 0) {
            const amounts = sectionOnly && landUnitId && line.amounts.some((a) => a.land_unit_id === landUnitId) ? line.amounts.filter((a) => a.land_unit_id === landUnitId) : line.amounts;
            return amounts.map((a) => ({ land_unit_id: a.land_unit_id, quantity: String(a.quantity), unit: a.unit, planned: `${formatNumber(a.quantity, locale, 3)} ${a.unit}` }));
        }
        return [{ land_unit_id: landUnitId ?? units[0]?.id ?? null, quantity: '', unit: defaultUnit(itemId), planned: null }];
    };

    const [lineId, setLineId] = useState(firstLine?.id ?? '');
    const [itemId, setItemId] = useState(firstLine?.item_id ?? options.items[0]?.value ?? '');
    const [method, setMethod] = useState(firstLine?.method ?? options.methods[0]?.value ?? '');
    const [warehouseId, setWarehouseId] = useState(warehouses[0]?.value ?? '');
    const [date, setDate] = useState(today());
    const [rows, setRows] = useState<AreaRow[]>(() => rowsFor(firstLine?.id ?? '', firstLine?.item_id ?? options.items[0]?.value ?? ''));
    const [notes, setNotes] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [failed, setFailed] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    const chooseLine = (id: string) => {
        setLineId(id);
        const line = lines.find((l) => l.id === id);
        const item = line?.item_id ?? itemId;
        if (line) {
            setItemId(line.item_id);
            setMethod(line.method);
        }
        setRows(rowsFor(id, item));
    };
    const setRow = (index: number, field: keyof AreaRow, value: string | null) => setRows(rows.map((row, i) => (i === index ? { ...row, [field]: value } : row)));
    const usedUnits = new Set(rows.map((r) => r.land_unit_id ?? ''));
    const nextUnit = units.find((u) => !usedUnits.has(u.id));

    const save = async () => {
        setBusy(true);
        setErrors({});
        setFailed(null);
        try {
            const response = await http.post<{ application: { id: string } }>(url, {
                fertilization_plan_line_id: lineId || null,
                item_id: lineId ? null : itemId,
                method: lineId ? null : method,
                warehouse_id: warehouseId,
                applied_on: date,
                notes: notes.trim() || null,
                areas: rows.map((row) => ({ land_unit_id: row.land_unit_id, quantity: row.quantity === '' ? null : Number(row.quantity), unit: row.unit })),
            });
            onSaved(response.application.id);
        } catch (error) {
            if (error instanceof HttpError && error.status === 422) setErrors(error.fieldErrors());
            else setFailed(t('common.error'));
        } finally {
            setBusy(false);
        }
    };

    const noWarehouse = warehouses.length === 0;
    const noItems = options.items.length === 0;
    const general = errors.areas ?? errors.fertilization_plan_line_id;

    return (
        <Modal
            open
            wide
            onClose={onClose}
            title={t('fertilizer.title')}
            footer={
                <>
                    <Button onClick={onClose}>{t('common.cancel')}</Button>
                    <Button variant="primary" onClick={save} disabled={busy || noWarehouse || noItems}>
                        {busy ? t('common.saving') : t('common.save')}
                    </Button>
                </>
            }
        >
            {failed && <Alert>{failed}</Alert>}
            {general && <Alert>{general}</Alert>}
            {noItems && <Alert tone="info">{t('fertilizer.no_fertilizers')}</Alert>}
            {noWarehouse && (
                <Alert tone="info">
                    {t('harvest.no_warehouse')}{' '}
                    {manageUrl && (
                        <a href={manageUrl} className="font-medium underline">
                            {t('harvest.add_warehouse')}
                        </a>
                    )}
                </Alert>
            )}
            <SelectField label={t('fertilizer.plan_line')} value={lineId} onChange={(e) => chooseLine(e.target.value)}>
                <option value="">{t('fertilizer.no_plan')}</option>
                {lines.map((line) => (
                    <option key={line.id} value={line.id}>
                        {[line.plan.name, line.item, line.schedule].filter(Boolean).join(' · ')}
                        {line.due_now ? ` (${t('fertilizer.due_now')})` : ''}
                    </option>
                ))}
            </SelectField>
            <div className="grid gap-3 sm:grid-cols-2">
                <SelectField
                    label={t('fertilizer.fertilizer')}
                    value={itemId}
                    disabled={!!lineId}
                    onChange={(e) => {
                        setItemId(e.target.value);
                        setRows(rows.map((row) => ({ ...row, unit: defaultUnit(e.target.value) })));
                    }}
                    error={errors.item_id}
                >
                    {options.items.map((item) => (
                        <option key={item.value} value={item.value}>
                            {item.label}
                        </option>
                    ))}
                </SelectField>
                <SelectField label={t('fertilizer.method')} value={method} disabled={!!lineId} onChange={(e) => setMethod(e.target.value)} error={errors.method}>
                    {options.methods.map((m) => (
                        <option key={m.value} value={m.value}>
                            {m.label}
                        </option>
                    ))}
                </SelectField>
                <SelectField label={t('fertilizer.warehouse')} value={warehouseId} onChange={(e) => setWarehouseId(e.target.value)} error={errors.warehouse_id}>
                    {warehouses.map((w) => (
                        <option key={w.value} value={w.value}>
                            {w.shared ? t('harvest.shared_warehouse', { name: w.label }) : w.label}
                        </option>
                    ))}
                </SelectField>
                <TextField label={t('fertilizer.date')} type="date" max={today()} value={date} onChange={(e) => setDate(e.target.value)} error={errors.applied_on} />
            </div>

            <fieldset className="space-y-2">
                <legend className="text-sm font-medium text-stone-700">{t('fertilizer.areas')}</legend>
                <p className="text-xs text-stone-500">{t('fertilizer.areas_hint')}</p>
                {rows.map((row, i) => (
                    <div key={i} className="grid grid-cols-2 items-start gap-2 rounded-md border border-stone-200 p-2 sm:grid-cols-[1fr_7rem_10rem_auto]">
                        <SelectField
                            label={t('fertilizer.section')}
                            value={row.land_unit_id ?? ''}
                            onChange={(e) => setRow(i, 'land_unit_id', e.target.value || null)}
                            error={errors[`areas.${i}.land_unit_id`]}
                            hint={row.planned ? t('fertilizer.planned', { amount: row.planned }) : undefined}
                        >
                            {units.length === 0 && <option value="">{t('fertilizer.whole_farm')}</option>}
                            {units.map((u) => (
                                <option key={u.id} value={u.id} disabled={u.id !== row.land_unit_id && usedUnits.has(u.id)}>
                                    {u.name}
                                </option>
                            ))}
                        </SelectField>
                        <TextField label={t('harvest.quantity')} type="number" min={0} step="any" inputMode="decimal" value={row.quantity} onChange={(e) => setRow(i, 'quantity', e.target.value)} error={errors[`areas.${i}.quantity`]} />
                        <SelectField label={t('harvest.unit')} value={row.unit} onChange={(e) => setRow(i, 'unit', e.target.value)} error={errors[`areas.${i}.unit`]}>
                            {unitsFor(itemId).map((u) => (
                                <option key={u.value} value={u.value}>
                                    {u.label}
                                </option>
                            ))}
                        </SelectField>
                        <Button variant="danger-ghost" className="mt-6" disabled={rows.length === 1} onClick={() => setRows(rows.filter((_, j) => j !== i))} aria-label={t('harvest.remove_lot')}>
                            ✕
                        </Button>
                    </div>
                ))}
                {nextUnit && (
                    <Button onClick={() => setRows([...rows, { land_unit_id: nextUnit.id, quantity: '', unit: defaultUnit(itemId), planned: null }])}>{t('fertilizer.add_section')}</Button>
                )}
            </fieldset>
            <TextArea label={t('plant.notes')} value={notes} onChange={(e) => setNotes(e.target.value)} error={errors.notes} maxLength={2000} />
        </Modal>
    );
}

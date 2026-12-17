import { useState } from 'react';
import { formatNumber } from '../../lib/format';
import { HttpError, http } from '../../lib/http';
import { useTranslation } from '../../lib/i18n';
import type { CropOption, CropSelection, HarvestOptions } from '../../types/farm';
import CropFields from '../CropFields';
import { Alert, Button, Modal, SelectField, TextArea, TextField } from '../ui';

interface Props {
    /** What was harvested: chosen plants, or everything in an area. */
    source: { plantIds: string[] } | { landUnitId: string; name: string };
    /** Crop of the plants when they all share one; otherwise the person picks it. */
    crop: CropSelection | null;
    crops: CropOption[];
    options: HarvestOptions;
    url: string;
    manageUrl: string | null;
    onClose: () => void;
    onSaved: (lots: string[]) => void;
}

interface LotRow {
    harvest_grade_id: string;
    quantity: string;
    unit: string;
    warehouse_id: string;
    sold_to: string;
    sale_price: string;
}

const today = () => new Date().toISOString().slice(0, 10);

/** Logs a harvest; each line (grade and quantity) goes into a warehouse as harvested-crop stock. */
export default function HarvestDialog({ source, crop, crops, options, url, manageUrl, onClose, onSaved }: Props) {
    const { t, locale } = useTranslation();
    const firstWarehouse = options.warehouses[0]?.value ?? '';
    const newLot = (grade = ''): LotRow => ({ harvest_grade_id: grade, quantity: '', unit: 'kg', warehouse_id: firstWarehouse, sold_to: '', sale_price: '' });
    const [date, setDate] = useState(today());
    const [selection, setSelection] = useState<CropSelection>(crop ?? { crop_id: null, crop_variety_id: null, rootstock_id: null });
    const [lots, setLots] = useState<LotRow[]>([newLot(options.grades[0]?.value ?? '')]);
    const [notes, setNotes] = useState('');
    const [overrideReason, setOverrideReason] = useState('');
    const sourceUnit = 'landUnitId' in source ? source.landUnitId : null;
    const [planId, setPlanId] = useState(() => options.plans.find((p) => p.land_unit_id === sourceUnit && sourceUnit !== null)?.value ?? '');
    const [flush, setFlush] = useState('');
    const [selling, setSelling] = useState(false);
    const leaf = selection.crop_id ? crops.find((c) => c.id === selection.crop_id)?.harvest_part === 'leaf' : false;
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [failed, setFailed] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    const setLot = (index: number, field: keyof LotRow, value: string) => setLots(lots.map((lot, i) => (i === index ? { ...lot, [field]: value } : lot)));
    const sourceText = 'plantIds' in source ? t('harvest.from_plants', { count: formatNumber(source.plantIds.length, locale) }) : t('harvest.from_area', { name: source.name });

    const save = async () => {
        setBusy(true);
        setErrors({});
        setFailed(null);
        try {
            const result = await http.post<{ harvest: { lots: string[] } }>(url, {
                harvested_on: date,
                crop_id: selection.crop_id,
                crop_variety_id: selection.crop_variety_id,
                ...('plantIds' in source ? { plant_ids: source.plantIds } : { land_unit_id: source.landUnitId }),
                notes: notes.trim() || null,
                phi_override_reason: overrideReason.trim() || null,
                harvest_plan_id: planId || null,
                flush_trigger: leaf && flush ? flush : null,
                lots: lots.map((lot) => ({
                    harvest_grade_id: lot.harvest_grade_id || null,
                    quantity: Number(lot.quantity),
                    unit: lot.unit,
                    warehouse_id: lot.warehouse_id,
                    sold_to: selling && lot.sold_to.trim() ? lot.sold_to.trim() : null,
                    sale_price: selling && lot.sale_price !== '' ? Number(lot.sale_price) : null,
                })),
            });
            onSaved(result.harvest.lots);
        } catch (error) {
            if (error instanceof HttpError && error.status === 422) setErrors(error.fieldErrors());
            else setFailed(t('common.error'));
        } finally {
            setBusy(false);
        }
    };

    const noWarehouse = options.warehouses.length === 0;
    const general = errors.plant_ids ?? errors.land_unit_id ?? errors.lots;

    return (
        <Modal
            open
            wide
            onClose={onClose}
            title={t('harvest.title')}
            footer={
                <>
                    <Button onClick={onClose}>{t('common.cancel')}</Button>
                    <Button variant="primary" onClick={save} disabled={busy || noWarehouse}>
                        {busy ? t('common.saving') : t('harvest.save')}
                    </Button>
                </>
            }
        >
            <p className="text-sm text-stone-600">{sourceText}</p>
            {failed && <Alert>{failed}</Alert>}
            {errors.phi && (
                <Alert>
                    <p>{errors.phi}</p>
                    {options.can_override_phi ? (
                        <div className="mt-2">
                            <TextArea label={t('harvest.override_reason')} value={overrideReason} onChange={(e) => setOverrideReason(e.target.value)} maxLength={2000} />
                            <p className="mt-1 text-xs">{t('harvest.override_help')}</p>
                        </div>
                    ) : (
                        <p className="mt-1 text-xs">{t('harvest.phi_owner_only')}</p>
                    )}
                </Alert>
            )}
            {general && <Alert>{general}</Alert>}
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
            <TextField label={t('harvest.date')} type="date" max={today()} value={date} onChange={(e) => setDate(e.target.value)} error={errors.harvested_on} />
            <CropFields crops={crops} value={selection} onChange={setSelection} errors={errors} allowNone={false} hideRootstock />
            {options.plans.length > 0 && (
                <SelectField label={t('harvest.plan')} value={planId} onChange={(e) => setPlanId(e.target.value)} error={errors.harvest_plan_id}>
                    <option value="">{t('harvest.no_plan')}</option>
                    {options.plans.map((p) => (
                        <option key={p.value} value={p.value}>
                            {p.label}
                        </option>
                    ))}
                </SelectField>
            )}
            {leaf && (
                <SelectField label={t('harvest.flush_trigger')} hint={t('harvest.flush_hint')} value={flush} onChange={(e) => setFlush(e.target.value)} error={errors.flush_trigger}>
                    <option value="">{t('common.none')}</option>
                    {options.flush_triggers.map((f) => (
                        <option key={f.value} value={f.value}>
                            {f.label}
                        </option>
                    ))}
                </SelectField>
            )}
            {options.can_sell && (
                <label className="flex items-center gap-2 text-sm">
                    <input type="checkbox" checked={selling} onChange={(e) => setSelling(e.target.checked)} />
                    {t('harvest.sold_at_harvest')}
                </label>
            )}

            <fieldset className="space-y-2">
                <legend className="text-sm font-medium text-stone-700">{t('harvest.lots')}</legend>
                {options.grades.length === 0 && <p className="text-xs text-stone-500">{t('harvest.no_grades')}</p>}
                {lots.map((lot, i) => (
                    <div key={i} className="grid grid-cols-2 items-start gap-2 rounded-md border border-stone-200 p-2 sm:grid-cols-[1fr_7rem_6rem_1fr_auto]">
                        <SelectField label={t('harvest.grade')} value={lot.harvest_grade_id} onChange={(e) => setLot(i, 'harvest_grade_id', e.target.value)} error={errors[`lots.${i}.harvest_grade_id`]}>
                            <option value="">{t('harvest.no_grade')}</option>
                            {options.grades.map((g) => (
                                <option key={g.value} value={g.value}>
                                    {g.label}
                                </option>
                            ))}
                        </SelectField>
                        <TextField label={t('harvest.quantity')} type="number" min={0} step="any" inputMode="decimal" value={lot.quantity} onChange={(e) => setLot(i, 'quantity', e.target.value)} error={errors[`lots.${i}.quantity`]} />
                        <SelectField label={t('harvest.unit')} value={lot.unit} onChange={(e) => setLot(i, 'unit', e.target.value)} error={errors[`lots.${i}.unit`] ?? (i === 0 ? errors.unit : undefined)}>
                            {options.units.map((u) => (
                                <option key={u.value} value={u.value}>
                                    {u.label}
                                </option>
                            ))}
                        </SelectField>
                        <SelectField label={t('harvest.warehouse')} value={lot.warehouse_id} onChange={(e) => setLot(i, 'warehouse_id', e.target.value)} error={errors[`lots.${i}.warehouse_id`]}>
                            {options.warehouses.map((w) => (
                                <option key={w.value} value={w.value}>
                                    {w.shared ? t('harvest.shared_warehouse', { name: w.label }) : w.label}
                                </option>
                            ))}
                        </SelectField>
                        {selling && (
                            <div className="col-span-2 grid gap-2 sm:col-span-5 sm:grid-cols-2">
                                <TextField label={t('harvest.buyer')} value={lot.sold_to} onChange={(e) => setLot(i, 'sold_to', e.target.value)} error={errors[`lots.${i}.sold_to`]} />
                                <TextField label={t('harvest.sale_price')} type="number" min={0} step="any" inputMode="decimal" value={lot.sale_price} onChange={(e) => setLot(i, 'sale_price', e.target.value)} error={errors[`lots.${i}.sale_price`]} />
                            </div>
                        )}
                        <Button variant="danger-ghost" className="mt-6" disabled={lots.length === 1} onClick={() => setLots(lots.filter((_, j) => j !== i))} aria-label={t('harvest.remove_lot')}>
                            ✕
                        </Button>
                    </div>
                ))}
                <Button onClick={() => setLots([...lots, newLot()])} disabled={lots.length >= 20}>
                    {t('harvest.add_lot')}
                </Button>
            </fieldset>
            <TextArea label={t('plant.notes')} value={notes} onChange={(e) => setNotes(e.target.value)} error={errors.notes} maxLength={2000} />
        </Modal>
    );
}

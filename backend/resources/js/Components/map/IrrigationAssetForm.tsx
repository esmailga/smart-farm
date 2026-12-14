import { useState, type FormEvent } from 'react';
import { HttpError, http } from '../../lib/http';
import { useTranslation } from '../../lib/i18n';
import type { Geometry, IrrigationAsset, IrrigationTypeOption, LandUnit, StatusOption } from '../../types/farm';
import { Alert, Button, Modal, SelectField, TextArea, TextField } from '../ui';

interface Props {
    /** Existing asset to edit, or null to create one from the drawn geometry. */
    asset: IrrigationAsset | null;
    type: string;
    geometry: Geometry | null;
    types: IrrigationTypeOption[];
    conditions: StatusOption[];
    units: LandUnit[];
    pumps: { id: string; name: string }[];
    url: string;
    onClose: () => void;
    onSaved: (asset: IrrigationAsset) => void;
}

const numberOrNull = (value: string) => (value.trim() === '' ? null : Number(value));

/** Name and details of a well, pump, tank, valve or pipe line. */
export default function IrrigationAssetForm({ asset, type, geometry, types, conditions, units, pumps, url, onClose, onSaved }: Props) {
    const { t } = useTranslation();
    const option = types.find((o) => o.value === (asset?.type ?? type)) ?? types[0];
    const has = (field: string) => option.fields.includes(field);
    const [data, setData] = useState({
        name: asset?.name ?? '',
        code: asset?.code ?? '',
        condition: asset?.condition ?? 'working',
        depth_m: asset?.depth_m?.toString() ?? '',
        capacity_m3: asset?.capacity_m3?.toString() ?? '',
        flow_rate_m3h: asset?.flow_rate_m3h?.toString() ?? '',
        diameter_mm: asset?.diameter_mm?.toString() ?? '',
        equipment_id: asset?.equipment_id ?? '',
        land_unit_ids: asset?.land_unit_ids ?? ([] as string[]),
        notes: asset?.notes ?? '',
    });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [failed, setFailed] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    const set = (field: keyof typeof data) => (e: { target: { value: string } }) => setData({ ...data, [field]: e.target.value });

    const submit = async (event: FormEvent) => {
        event.preventDefault();
        setSaving(true);
        setErrors({});
        setFailed(null);
        const payload: Record<string, unknown> = {
            name: data.name,
            code: data.code || null,
            condition: data.condition,
            notes: data.notes || null,
            ...(has('depth_m') ? { depth_m: numberOrNull(data.depth_m) } : {}),
            ...(has('capacity_m3') ? { capacity_m3: numberOrNull(data.capacity_m3) } : {}),
            ...(has('flow_rate_m3h') ? { flow_rate_m3h: numberOrNull(data.flow_rate_m3h) } : {}),
            ...(has('diameter_mm') ? { diameter_mm: numberOrNull(data.diameter_mm) } : {}),
            ...(has('equipment_id') ? { equipment_id: data.equipment_id || null } : {}),
            ...(has('land_unit_ids') ? { land_unit_ids: data.land_unit_ids } : {}),
            ...(asset ? {} : { type: option.value, geometry }),
        };
        try {
            const result = asset ? await http.patch<{ asset: IrrigationAsset }>(`${url}/${asset.id}`, payload) : await http.post<{ asset: IrrigationAsset }>(url, payload);
            onSaved(result.asset);
        } catch (error) {
            if (error instanceof HttpError && error.status === 422) setErrors(error.fieldErrors());
            else setFailed(t('common.error'));
        } finally {
            setSaving(false);
        }
    };

    const areas = units.filter((u) => u.type !== 'row');
    const toggleArea = (id: string) =>
        setData({ ...data, land_unit_ids: data.land_unit_ids.includes(id) ? data.land_unit_ids.filter((x) => x !== id) : [...data.land_unit_ids, id] });

    return (
        <Modal
            open
            onClose={onClose}
            title={asset ? t('irrigation.edit_title', { type: option.label }) : t('irrigation.create_title', { type: option.label })}
            footer={
                <>
                    <Button onClick={onClose}>{t('common.cancel')}</Button>
                    <Button variant="primary" type="submit" form="irrigation-form" disabled={saving}>
                        {saving ? t('common.saving') : t('common.save')}
                    </Button>
                </>
            }
        >
            <form id="irrigation-form" onSubmit={submit} className="space-y-4" noValidate>
                {failed && <Alert>{failed}</Alert>}
                {errors.geometry && <Alert>{errors.geometry}</Alert>}
                <TextField label={t('irrigation.name')} value={data.name} onChange={set('name')} error={errors.name} required maxLength={255} autoFocus />
                <div className="grid grid-cols-2 gap-3">
                    <TextField label={t('irrigation.code')} value={data.code} onChange={set('code')} error={errors.code} maxLength={32} dir="ltr" />
                    <SelectField label={t('irrigation.condition')} value={data.condition} onChange={set('condition')} error={errors.condition}>
                        {conditions.map((c) => (
                            <option key={c.value} value={c.value}>
                                {c.label}
                            </option>
                        ))}
                    </SelectField>
                    {has('depth_m') && <TextField label={t('irrigation.depth_m')} type="number" min={0} step="any" inputMode="decimal" value={data.depth_m} onChange={set('depth_m')} error={errors.depth_m} />}
                    {has('flow_rate_m3h') && <TextField label={t('irrigation.flow_rate_m3h')} type="number" min={0} step="any" inputMode="decimal" value={data.flow_rate_m3h} onChange={set('flow_rate_m3h')} error={errors.flow_rate_m3h} />}
                    {has('capacity_m3') && <TextField label={t('irrigation.capacity_m3')} type="number" min={0} step="any" inputMode="decimal" value={data.capacity_m3} onChange={set('capacity_m3')} error={errors.capacity_m3} />}
                    {has('diameter_mm') && <TextField label={t('irrigation.diameter_mm')} type="number" min={1} step={1} inputMode="numeric" value={data.diameter_mm} onChange={set('diameter_mm')} error={errors.diameter_mm} />}
                </div>
                {has('equipment_id') && (
                    <SelectField label={t('irrigation.equipment')} value={data.equipment_id} onChange={set('equipment_id')} error={errors.equipment_id} hint={t('irrigation.equipment_hint')}>
                        <option value="">{t('irrigation.no_equipment')}</option>
                        {pumps.map((p) => (
                            <option key={p.id} value={p.id}>
                                {p.name}
                            </option>
                        ))}
                    </SelectField>
                )}
                {has('land_unit_ids') && (
                    <fieldset>
                        <legend className="text-sm font-medium text-stone-700">{t('irrigation.waters')}</legend>
                        {areas.length === 0 ? (
                            <p className="mt-1 text-sm text-stone-500">{t('irrigation.no_areas')}</p>
                        ) : (
                            <div className="mt-1 max-h-40 space-y-1 overflow-y-auto rounded-md border border-stone-200 p-2">
                                {areas.map((u) => (
                                    <label key={u.id} className="flex items-center gap-2 text-sm">
                                        <input type="checkbox" checked={data.land_unit_ids.includes(u.id)} onChange={() => toggleArea(u.id)} className="rounded border-stone-300 text-green-700" />
                                        <span>
                                            {u.name} <span className="text-stone-500">· {u.type_label}</span>
                                        </span>
                                    </label>
                                ))}
                            </div>
                        )}
                        {errors.land_unit_ids && <p className="mt-1 text-sm text-red-600">{errors.land_unit_ids}</p>}
                    </fieldset>
                )}
                <TextArea label={t('irrigation.notes')} value={data.notes} onChange={set('notes')} error={errors.notes} maxLength={2000} />
            </form>
        </Modal>
    );
}

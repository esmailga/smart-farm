import { useMemo, useState, type FormEvent } from 'react';
import { HttpError, http } from '../../lib/http';
import { useTranslation } from '../../lib/i18n';
import type { CropOption, CropSelection, Geometry, LandUnit, LandUnitTypeOption } from '../../types/farm';
import CropFields from '../CropFields';
import { Alert, Button, Modal, SelectField, TextArea, TextField } from '../ui';

interface Props {
    open: boolean;
    /** Existing unit to edit, or null to create one. */
    unit: LandUnit | null;
    geometry: Geometry | null;
    defaultParentId: string | null;
    units: LandUnit[];
    types: LandUnitTypeOption[];
    crops: CropOption[];
    createUrl: string;
    onClose: () => void;
    onSaved: (unit: LandUnit) => void;
}

export default function LandUnitForm({ open, unit, geometry, defaultParentId, units, types, crops, createUrl, onClose, onSaved }: Props) {
    const { t } = useTranslation();
    const shape = geometry?.type === 'LineString' ? 'LineString' : 'Polygon';
    // A new area follows its parent's level (field > block > section > bed); a line is a row.
    const suggestedType = (parentId: string) => {
        if (shape === 'LineString') return 'row';
        const parentType = units.find((u) => u.id === parentId)?.type;
        return types.find((type) => type.value === parentType)?.child_default ?? 'field';
    };
    const [typeTouched, setTypeTouched] = useState(false);

    const [data, setData] = useState({
        type: unit?.type ?? suggestedType(defaultParentId ?? ''),
        name: unit?.name ?? '',
        code: unit?.code ?? '',
        parent_id: unit?.parent_id ?? defaultParentId ?? '',
        color: unit?.color ?? '',
        notes: unit?.notes ?? '',
    });
    const [crop, setCrop] = useState<CropSelection>({ crop_id: unit?.crop_id ?? null, crop_variety_id: unit?.crop_variety_id ?? null, rootstock_id: null });
    const [plantedOn, setPlantedOn] = useState(unit?.planted_on ?? '');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [failed, setFailed] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    // A unit cannot sit inside itself or its own sub-areas.
    const parentOptions = useMemo(() => {
        if (!unit) return units;
        const blocked = new Set([unit.id]);
        let grew = true;
        while (grew) {
            grew = false;
            for (const u of units) {
                if (u.parent_id && blocked.has(u.parent_id) && !blocked.has(u.id)) {
                    blocked.add(u.id);
                    grew = true;
                }
            }
        }
        return units.filter((u) => !blocked.has(u.id));
    }, [unit, units]);

    const submit = async (event: FormEvent) => {
        event.preventDefault();
        setSaving(true);
        setErrors({});
        setFailed(null);
        const payload = {
            ...data,
            code: data.code || null,
            parent_id: data.parent_id || null,
            color: data.color || null,
            notes: data.notes || null,
            crop_id: crop.crop_id,
            crop_variety_id: crop.crop_variety_id,
            planted_on: crop.crop_id ? plantedOn || null : null,
            ...(unit ? {} : { geometry }),
        };
        try {
            const result = unit
                ? await http.patch<{ land_unit: LandUnit }>(`${createUrl}/${unit.id}`, payload)
                : await http.post<{ land_unit: LandUnit }>(createUrl, payload);
            onSaved(result.land_unit);
        } catch (error) {
            if (error instanceof HttpError && error.status === 422) setErrors(error.fieldErrors());
            else setFailed(t('common.error'));
        } finally {
            setSaving(false);
        }
    };

    return (
        <Modal
            open={open}
            onClose={onClose}
            title={unit ? t('land_unit.edit_title') : t('land_unit.create_title')}
            footer={
                <>
                    <Button onClick={onClose}>{t('common.cancel')}</Button>
                    <Button variant="primary" type="submit" form="land-unit-form" disabled={saving}>
                        {saving ? t('common.saving') : t('common.save')}
                    </Button>
                </>
            }
        >
            <form id="land-unit-form" onSubmit={submit} className="space-y-4" noValidate>
                {failed && <Alert>{failed}</Alert>}
                {errors.geometry && <Alert>{errors.geometry}</Alert>}
                {!unit && !geometry && <Alert tone="info">{t('land_unit.no_shape_hint')}</Alert>}
                <SelectField
                    label={t('land_unit.type')}
                    value={data.type}
                    onChange={(e) => {
                        setTypeTouched(true);
                        setData({ ...data, type: e.target.value });
                    }}
                    error={errors.type}
                >
                    {types.map((type) => (
                        <option key={type.value} value={type.value}>
                            {type.label}
                        </option>
                    ))}
                </SelectField>
                <TextField label={t('land_unit.name')} value={data.name} onChange={(e) => setData({ ...data, name: e.target.value })} error={errors.name} required maxLength={255} autoFocus />
                <TextField label={t('land_unit.code')} value={data.code} onChange={(e) => setData({ ...data, code: e.target.value })} error={errors.code} maxLength={32} dir="ltr" hint={t('land_unit.code_hint')} />
                <SelectField
                    label={t('land_unit.parent')}
                    value={data.parent_id}
                    onChange={(e) => {
                        const parentId = e.target.value;
                        // Keep the suggestion in step with the parent until the user picks a type.
                        setData({
                            ...data,
                            parent_id: parentId,
                            type: unit || typeTouched ? data.type : suggestedType(parentId),
                        });
                    }}
                    error={errors.parent_id}
                >
                    <option value="">{t('land_unit.no_parent')}</option>
                    {parentOptions.map((u) => (
                        <option key={u.id} value={u.id}>
                            {u.name} · {u.type_label}
                        </option>
                    ))}
                </SelectField>
                <details open={!!crop.crop_id || !!errors.crop_id || !!errors.planted_on} className="rounded-md border border-stone-200 p-3">
                    <summary className="cursor-pointer text-sm font-medium text-stone-700">{t('land_unit.crop')}</summary>
                    <div className="mt-2 space-y-3">
                        <p className="text-xs text-stone-500">{t('land_unit.crop_hint')}</p>
                        <CropFields crops={crops} value={crop} onChange={setCrop} errors={errors} hideRootstock />
                        {crop.crop_id && <TextField label={t('land_unit.planted_on')} type="date" value={plantedOn} onChange={(e) => setPlantedOn(e.target.value)} error={errors.planted_on} />}
                    </div>
                </details>
                <div>
                    <label className="flex items-center gap-3 text-sm font-medium text-stone-700">
                        {t('land_unit.color')}
                        <input
                            type="color"
                            value={data.color || types.find((type) => type.value === data.type)?.color || '#16a34a'}
                            onChange={(e) => setData({ ...data, color: e.target.value })}
                            className="h-8 w-12 cursor-pointer rounded border border-stone-300"
                        />
                        {data.color && (
                            <button type="button" className="text-xs text-green-700 hover:underline" onClick={() => setData({ ...data, color: '' })}>
                                {t('land_unit.default_color')}
                            </button>
                        )}
                    </label>
                    {errors.color && <p className="mt-1 text-sm text-red-600">{errors.color}</p>}
                </div>
                <TextArea label={t('land_unit.notes')} value={data.notes} onChange={(e) => setData({ ...data, notes: e.target.value })} error={errors.notes} maxLength={2000} />
            </form>
        </Modal>
    );
}

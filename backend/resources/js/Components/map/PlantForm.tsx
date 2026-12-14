import { useState, type FormEvent } from 'react';
import { HttpError, http } from '../../lib/http';
import { useTranslation } from '../../lib/i18n';
import type { CropOption, CropSelection, LandUnit, Plant, StatusOption } from '../../types/farm';
import CropFields from '../CropFields';
import { Alert, Button, SelectField, TextArea, TextField } from '../ui';

interface Props {
    plant: Plant | null;
    /** Where a new plant goes (from a click on the map). */
    position: [number, number] | null;
    defaultLandUnitId: string | null;
    units: LandUnit[];
    statuses: StatusOption[];
    crops: CropOption[];
    /** Crop chosen for the previous new plant, so planting a row needs no repeat. */
    defaultCrop?: CropSelection;
    url: string;
    onCancel: () => void;
    onSaved: (plant: Plant) => void;
}

const numberOrNull = (value: string) => (value.trim() === '' ? null : Number(value));

/** Create or edit one plant. Leaving the area empty lets the server pick the area around the plant. */
export default function PlantForm({ plant, position, defaultLandUnitId, units, statuses, crops, defaultCrop, url, onCancel, onSaved }: Props) {
    const { t } = useTranslation();
    const [data, setData] = useState({
        tag_code: plant?.tag_code ?? '',
        status: plant?.status ?? 'healthy',
        land_unit_id: plant?.land_unit_id ?? defaultLandUnitId ?? '',
        row_no: plant?.row_no?.toString() ?? '',
        position_no: plant?.position_no?.toString() ?? '',
        planted_at: plant?.planted_at ?? '',
        source: plant?.source ?? '',
        health_score: plant?.health_score?.toString() ?? '',
        height_cm: plant?.height_cm?.toString() ?? '',
        canopy_diameter_cm: plant?.canopy_diameter_cm?.toString() ?? '',
        trunk_circumference_cm: plant?.trunk_circumference_cm?.toString() ?? '',
        notes: plant?.notes ?? '',
    });
    const [crop, setCrop] = useState<CropSelection>(
        plant ? { crop_id: plant.crop_id, crop_variety_id: plant.crop_variety_id, rootstock_id: plant.rootstock_id } : (defaultCrop ?? { crop_id: null, crop_variety_id: null, rootstock_id: null }),
    );
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [failed, setFailed] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    const set = (field: keyof typeof data) => (event: { target: { value: string } }) => setData({ ...data, [field]: event.target.value });

    const submit = async (event: FormEvent) => {
        event.preventDefault();
        setSaving(true);
        setErrors({});
        setFailed(null);
        const payload = {
            ...(position ? { longitude: position[0], latitude: position[1] } : {}),
            tag_code: data.tag_code.trim() || null,
            status: data.status,
            land_unit_id: data.land_unit_id || null,
            row_no: numberOrNull(data.row_no),
            position_no: numberOrNull(data.position_no),
            planted_at: data.planted_at || null,
            source: data.source.trim() || null,
            health_score: numberOrNull(data.health_score),
            height_cm: numberOrNull(data.height_cm),
            canopy_diameter_cm: numberOrNull(data.canopy_diameter_cm),
            trunk_circumference_cm: numberOrNull(data.trunk_circumference_cm),
            notes: data.notes.trim() || null,
            ...crop,
        };
        try {
            const result = plant ? await http.patch<{ plant: Plant }>(`${url}/${plant.id}`, payload) : await http.post<{ plant: Plant }>(url, payload);
            onSaved(result.plant);
        } catch (error) {
            if (error instanceof HttpError && error.status === 422) setErrors(error.fieldErrors());
            else setFailed(t('common.error'));
        } finally {
            setSaving(false);
        }
    };

    return (
        <form onSubmit={submit} className="space-y-3" noValidate>
            {failed && <Alert>{failed}</Alert>}
            {(errors.longitude || errors.latitude) && <Alert>{errors.longitude ?? errors.latitude}</Alert>}
            <TextField label={t('plant.tag_code')} value={data.tag_code} onChange={set('tag_code')} error={errors.tag_code} maxLength={32} dir="ltr" hint={plant ? undefined : t('plant.tag_code_hint')} />
            <CropFields crops={crops} value={crop} onChange={setCrop} errors={errors} />
            <SelectField label={t('plant.status')} value={data.status} onChange={set('status')} error={errors.status}>
                {statuses.map((status) => (
                    <option key={status.value} value={status.value}>
                        {status.label}
                    </option>
                ))}
            </SelectField>
            <SelectField label={t('plant.land_unit')} value={data.land_unit_id} onChange={set('land_unit_id')} error={errors.land_unit_id}>
                <option value="">{plant ? t('plant.no_land_unit') : t('plant.auto_land_unit')}</option>
                {units.map((u) => (
                    <option key={u.id} value={u.id}>
                        {u.name} · {u.type_label}
                    </option>
                ))}
            </SelectField>
            <div className="grid grid-cols-2 gap-3">
                <TextField label={t('plant.row_no')} type="number" min={1} inputMode="numeric" value={data.row_no} onChange={set('row_no')} error={errors.row_no} />
                <TextField label={t('plant.position_no')} type="number" min={1} inputMode="numeric" value={data.position_no} onChange={set('position_no')} error={errors.position_no} />
            </div>
            <TextField label={t('plant.planted_at')} type="date" value={data.planted_at} onChange={set('planted_at')} error={errors.planted_at} />
            <TextField label={t('plant.source')} value={data.source} onChange={set('source')} error={errors.source} maxLength={255} hint={t('plant.source_hint')} />
            <TextField label={t('plant.health_score')} type="number" min={0} max={100} inputMode="numeric" value={data.health_score} onChange={set('health_score')} error={errors.health_score} hint={t('plant.health_score_hint')} />
            <div className="grid grid-cols-3 gap-2">
                <TextField label={t('plant.height_cm')} type="number" min={0} step="any" inputMode="decimal" value={data.height_cm} onChange={set('height_cm')} error={errors.height_cm} />
                <TextField label={t('plant.canopy_diameter_cm')} type="number" min={0} step="any" inputMode="decimal" value={data.canopy_diameter_cm} onChange={set('canopy_diameter_cm')} error={errors.canopy_diameter_cm} />
                <TextField label={t('plant.trunk_circumference_cm')} type="number" min={0} step="any" inputMode="decimal" value={data.trunk_circumference_cm} onChange={set('trunk_circumference_cm')} error={errors.trunk_circumference_cm} />
            </div>
            <TextArea label={t('plant.notes')} value={data.notes} onChange={set('notes')} error={errors.notes} maxLength={2000} />
            <div className="flex justify-end gap-2 pt-1">
                <Button onClick={onCancel}>{t('common.cancel')}</Button>
                <Button variant="primary" type="submit" disabled={saving}>
                    {saving ? t('common.saving') : t('common.save')}
                </Button>
            </div>
        </form>
    );
}
